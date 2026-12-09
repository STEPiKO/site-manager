"""Фиксированные системные команды; не принимает argv от protocol/CLI."""
import os
import selectors
import signal
import subprocess
import time

from preflight_protocol import Parameters
from preflight_observers import Uncertain

ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C', 'HOME': '/root'}


def command(action, site: Parameters):
    site = Parameters(site.domain_ascii, site.driver, site.php_version, site.document_root)
    name = site.identity
    # shadow 4.17.4: --system исключает mail spool; CREATE_MAIL_SPOOL не ключ -K.
    commands = {
        'group_create': ('/usr/sbin/groupadd', '--system', name),
        'group_remove': ('/usr/sbin/groupdel', name),
        'user_create': ('/usr/sbin/useradd', '--system', '--no-create-home', '--no-user-group',
                        '--no-log-init', '--gid', name, '--home-dir', site.infrastructure()['runtime'],
                        '--shell', '/usr/sbin/nologin', '--password', '!',
                        '-K', 'SUB_UID_COUNT=0', '-K', 'SUB_GID_COUNT=0', name),
        'user_remove': ('/usr/sbin/userdel', name),
        'nginx_validate': ('/usr/sbin/nginx', '-t'),
        'nginx_reload': ('/usr/bin/systemctl', 'reload', 'nginx.service'),
        'nginx_active': ('/usr/bin/systemctl', 'is-active', '--quiet', 'nginx.service'),
    }
    if site.php_version:
        commands.update({
            'fpm_validate': (f'/usr/sbin/php-fpm{site.php_version}', '-t'),
            'fpm_reload': ('/usr/bin/systemctl', 'reload', f'php{site.php_version}-fpm.service'),
            'fpm_active': ('/usr/bin/systemctl', 'is-active', '--quiet', f'php{site.php_version}-fpm.service'),
        })
    if action not in commands:
        raise ValueError('unsupported_command')
    return commands[action]


STDERR_LIMIT = 4096


def diagnostic_stderr(raw):
    """Только точные безопасные строки; произвольные configs/passwords не сохраняются."""
    allowed = {
        "configuration error - unknown item 'CREATE_MAIL_SPOOL' (notify administrator)",
        "configuration error - unknown item 'SUB_UID_COUNT' (notify administrator)",
        "configuration error - unknown item 'SUB_GID_COUNT' (notify administrator)",
        'useradd: -K requires KEY=VALUE',
        "useradd: can't create user",
        "useradd: can't create group",
        "useradd: can't create subordinate user IDs",
        "useradd: can't create subordinate group IDs",
        'useradd: Permission denied.',
        'useradd: cannot lock /etc/passwd; try again later.',
        'groupadd: cannot lock /etc/group; try again later.',
    }
    lines = raw.decode('utf-8', errors='replace').splitlines()
    safe = list(dict.fromkeys(line if line in allowed else '[redacted stderr]' for line in lines))
    return '\n'.join(safe[:8])


class FixedProcess:
    def __init__(self, diagnostic=None):
        self.diagnostic = diagnostic

    def run(self, action, site, budget):
        argv = command(action, site)
        stderr = bytearray()
        report = {'action': action, 'status': 'failed', 'exit_code': None, 'signal': None,
                  'errno': None, 'reason': 'process_interrupted', 'stderr_bytes': 0}
        try:
            self._run(argv, budget, stderr, report)
            report.update(status='completed', reason='process_completed')
        except TimeoutError:
            report['reason'] = 'process_timeout'
            raise
        except OSError as error:
            report.update(reason='process_os_error', errno=error.errno)
            raise
        except Exception as error:
            # Не сохранять str(error): оно может содержать argv или секреты.
            if type(error) is ValueError and error.args in (('process_output_limit',), ('system_operation_failed',)):
                report['reason'] = error.args[0]
            elif isinstance(error, Uncertain):
                report['reason'] = 'process_budget_or_trust_failure'
            raise
        finally:
            if self.diagnostic is not None and (report['status'] != 'completed' or report['stderr_bytes']):
                report['stderr'] = diagnostic_stderr(bytes(stderr))
                report['stderr_truncated'] = report['stderr_bytes'] > STDERR_LIMIT
                self.diagnostic(report)

    def _run(self, argv, budget, stderr, report):
        budget.tick()
        process = subprocess.Popen(argv, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                                   stderr=subprocess.PIPE, shell=False, env=ENV, cwd='/',
                                   close_fds=True, start_new_session=True)
        selector = selectors.DefaultSelector()
        size = 0
        try:
            for stream in (process.stdout, process.stderr):
                os.set_blocking(stream.fileno(), False)
                selector.register(stream, selectors.EVENT_READ)
            while selector.get_map():
                budget.tick()
                for key, _ in selector.select(min(0.05, max(0, budget.until - budget.clock()))):
                    raw = os.read(key.fd, 4096)
                    size += len(raw)
                    if key.fileobj is process.stderr:
                        report['stderr_bytes'] += len(raw)
                        stderr.extend(raw[:max(0, STDERR_LIMIT - len(stderr))])
                    if size > 65536:
                        raise ValueError('process_output_limit')
                    if not raw:
                        selector.unregister(key.fileobj)
            # WNOWAIT удерживает PID leader до group cleanup: исключаем PID reuse.
            while True:
                budget.tick()
                outcome = os.waitid(os.P_PID, process.pid, os.WEXITED | os.WNOHANG | os.WNOWAIT)
                if outcome is not None:
                    break
                time.sleep(0.01)
            if outcome.si_code == os.CLD_EXITED:
                report['exit_code'] = outcome.si_status
            else:
                report['signal'] = outcome.si_status
            if outcome.si_code != os.CLD_EXITED or outcome.si_status != 0:
                raise ValueError('system_operation_failed')
        finally:
            selector.close()
            # Уничтожаем и descendants, оставшиеся после завершения leader.
            for sig in (signal.SIGTERM, signal.SIGKILL):
                try:
                    os.killpg(process.pid, sig)
                except ProcessLookupError:
                    pass
                if sig == signal.SIGTERM:
                    time.sleep(0.05)
            try:
                process.wait(timeout=0.2)
            except subprocess.TimeoutExpired:
                # Kernel D-state не получает обещания гарантированного reap.
                raise TimeoutError('process_reap_pending')
            finally:
                process.stdout.close()
                process.stderr.close()
