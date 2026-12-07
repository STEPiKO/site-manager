"""Switch this project's FPM and persist the matching CLI version."""
import pathlib
import re
import subprocess
import sys

root = pathlib.Path(__file__).resolve().parents[1]
laradock = pathlib.Path(sys.argv[1]).resolve()
version = sys.argv[2]
if version not in ('8.4', '8.5'):
    sys.exit('Supported versions: 8.4, 8.5')

def run(*args):
    subprocess.run(['docker', 'compose', *args], cwd=laradock, check=True)

service = 'php-fpm' + version.replace('.', '')
try:
    run('exec', '-T', service, 'php', '-r',
        f'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === {version[-1]} ? 0 : 1);')
except subprocess.CalledProcessError:
    sys.exit(f'Cannot verify PHP {version} in {service}. '
             f'Run: make php-up PHP_VERSION={version}. '
             'If it fails, check the container logs. Configuration was not changed.')
config = laradock / 'nginx/sites/site-manager.conf'
original = config.read_text()
updated, count = re.subn(r'(set \$site_manager_php )php-fpm8[45]:9000;',
                         rf'\g<1>{service}:9000;', original)
if count != 1:
    sys.exit('Expected one site-manager PHP upstream')
try:
    config.write_text(updated)
    run('exec', '-T', 'nginx', 'nginx', '-t')
    run('exec', '-T', 'nginx', 'nginx', '-s', 'reload')
except Exception:
    config.write_text(original)
    raise
(root / '.php-version.mk').write_text(f'PHP_VERSION := {version}\n')
print(f'site-manager: PHP {version} (FPM and CLI)')
