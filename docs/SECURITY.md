# SECURITY

## Действующая модель Site Manager Lite

Single-admin Debian: root и системные пакеты/configuration trusted. Активный
mutating entrypoint — `bin/site-helper` установленной root-owned PHP release;
`site` по-прежнему запрещает прямой root запуск. Явный sudo с обычной административной
авторизацией, без новых NOPASSWD/wildcard правил. Исторический v1 helper.healthcheck
не расширяется. Подробности активного workflow — ARCHITECTURE.md.

Защита: allowlist операций/типов, ext-intl IDN, вычисляемые фиксированные пути,
запрет symlink/hardlink в конфигурациях, root ownership и запрет group/other write,
проверка владельцев source/runtime, создание дерева до передачи web, узкие ACL,
argv Symfony Process, flock, backup, native configtest перед reload.
Нельзя параллельно менять управляемые конфигурации сторонними инструментами.
При `sites.pending` сначала вручную сверить ресурсы и backup, не удалять marker вслепую.

Границы: нет защиты от hostile root, компрометации Debian packages или deploy-user web,
который владеет всеми исходниками. Не гарантируется crash durability/recovery/loaded
state; metadata check не является descriptor-based transaction. Mutable trees не
обходятся с root для выполнения кода или рекурсивного chown. UID после удаления
сохраняется. Логи могут содержать данные приложения и выдаются только по запросу;
сырые config dumps и stderr системных команд в ответе не раскрываются.

Ниже сохранены исторические контракты v0.3/v0.4 complex executor. Approval gates,
authority и custom ICU binding не применяются к Lite endpoint.

Утилита /opt/site-manager принадлежит root. Deploy-пользователь web, home /var/www/web. Сайты /var/www/<domain>; отдельный runtime-пользователь без shell. Код принадлежит web, runtime пишет только в необходимые каталоги. Nginx www-data получает ACL только к публичным файлам; .git, ключи и секреты закрыты. Git, Composer, Artisan и build никогда не запускаются от root. Нельзя загружать изменяемые пользователем PHP-файлы или шаблоны в привилегированный процесс. Не использовать широкие sudoers wildcard rules. Перед будущими изменениями проверять пути и все компоненты symlink, владельцев и права. Адаптер отклоняет symlink во всех компонентах пути; конкурентная подмена между проверкой и чтением пока не исключена. Site info намеренно не выводит содержимое YAML.

## Privilege Management 0.3.0 — implementation and integration verified, production deployment pending

Единственная разрешённая операция — helper.healthcheck. nginx.configtest и php.fpm.configtest запрещены независимо в PHP DTO и Python helper. Configtest/reload требуют отдельной trust policy для configuration-dependent execution, include, modules и расширений; универсального анализатора нет. Doctor показывает SKIP с причиной.

Протокол v1 неизменен: version/operation/parameters/dry_run, строгие типы, отсутствие неизвестных/дублирующихся полей, 4096 байт ввода. Ответ version/status. PHP остаётся от web. Python запускается фиксированным `/usr/bin/python3 -I /usr/local/libexec/site-manager/helper.py`; isolated mode обязателен, cwd=/, окружение фиксировано. Gateway явно исключает наследуемые переменные перед sudo -n. Суммарный stdout/stderr ограничен 4096 байт; превышение немедленно останавливает transport, timeout 20 секунд.

Общий helper deadline 5 секунд действует с начала main через stdin, валидацию, filesystem checks, неблокирующий flock, audit и вывод. Рекурсивный обход удалён: только фиксированные пути с максимум 16 компонентами. Каждый компонент проверяется lstat: root ownership, отсутствие group/other write и symlinks; regular files требуют nlink=1. Lock и audit открываются O_NOFOLLOW/O_NONBLOCK с повторной fstat-проверкой. Пользовательские каталоги не используются.

Audit: фиксированный root-owned `/var/log/site-manager/helper-audit.jsonl`, создаётся независимым установщиком. До чтения stdin записывается start с внутренним correlation_id (UUID), operation=pending; finish использует тот же ID и содержит allowlisted operation/rejected, status, duration_ms, ОС uid/euid/ppid и явно unverified SUDO_UID hint. Нет payload, секретов и вывода программ. При недоступном audit ответ unavailable (либо timeout при исчерпании deadline), фиксированное предупреждение в stderr; успешный результат без audit не выдаётся. Ожидание stdin и основная обработка ограничены deadline минус резерв до 250 ms для finish, включённый в исходные 5 секунд. Timeout оставляет start и, если audit доступен, finish=timeout. При отказе audit или зависании ядра finish может отсутствовать: незавершённые start и stderr требуют мониторинга. Недоступность начального audit исключает чтение stdin и успешный ответ. Ротация должна сохранять root ownership, nlink=1 и безопасные права.

Helper больше не запускает subprocess. До возвращения таких операций обязательны start_new_session=True, отдельная process group, SIGTERM → ограниченный grace → SIGKILL → wait/reap, включая потомков; не внедряется неиспользуемый framework. Ни сигналы, ни deadlines не дают абсолютной гарантии завершения процесса в uninterruptible sleep. Клиент имеет независимый timeout; принудительное завершение sudo не означает право PHP убить root-потомка.

web имеет полный sudo: helper ограничивает API приложения, не самого пользователя. NOPASSWD не активируется production-установщиком. Manifest/SHA-256 не доказывает происхождение кода. Root, ОС и системный Python остаются доверенными. Интеграция healthcheck подтверждена на Debian VM; это не расширяет allowlist и не заменяет review будущих операций.

## Подтверждение Debian VM и ротация audit

По результатам предоставленного пользователем испытания Debian 13.8 ARM64 VM подтверждены root install/reinstall, visudo, PASSWD denial/NOPASSWD authorization/cleanup, healthcheck, allowlist rejection, flock busy, start/finish correlation. Stalled stdin завершился timeout за 4755 ms; missing audit → unavailable, unsafe lock permissions/hardlink lock → invalid; восстановление ownership/permissions возвращает healthcheck.

Независимый helper installer устанавливает `/etc/logrotate.d/site-manager-helper`: daily, rotate 14, maxsize 10M, compress, delaycompress, missingok, notifempty, create 0600 root root, su root root. Без copytruncate и service restart. Корни и существующая policy проверяются на ownership/permissions/symlinks/hardlinks; неизвестное содержимое не заменяется. Policy публикуется без перезаписи существующего объекта; повторная установка допускается лишь при точном совпадении.

Helper открывает audit для каждого события. При rename уже открытый fd пишет в прежний inode (.1), следующая запись открывает новый файл. delaycompress сохраняет свежий rotated файл несжатым; start/finish могут находиться в разных файлах, поиск выполняется по correlation_id. Между rename и create файл временно отсутствует: helper возвращает unavailable, а не создаёт файл и не выдаёт успех без audit. Нет гарантии finish при отказе ФС/исчерпании deadline. maxsize проверяется только при запуске logrotate, не является жёсткой квотой; более частые запуски при необходимости настраивает администратор отдельно. Реальная принудительная ротация и PHP Gateway E2E подтверждены на VM. Конкурентная запись во время реальной ротации отдельно не тестировалась; описанное поведение при гонке остаётся моделью, а не результатом этого интеграционного прогона.

## Финальная интеграционная проверка v0.3.0

Debian 13.8 ARM64 (Lima VM), PHP 8.4.28, Composer 2.11.3, logrotate 3.22.0. Подтверждены: bundle 17 dependencies/server/site 0.3.0; независимая установка helper и policy, идентичной helper/logrotate.conf (root:root 0644, nlink=1). При принудительной ротации SHA256 до ротации и .1 совпал, сохранены все 5212 байт; новый audit root:root 0600, nlink=1. Healthcheck и связанные start/finish после ротации успешны.

Реальный Symfony Process → sudo -n → helper дал unavailable до sudo -v, ok после аутентификации в том же TTY и unavailable после sudo -K; все три проверочных exit code = 0, audit correlation ID совпал. Временная PASSWD-policy удалена, пароль тестового пользователя заблокирован, visudo -c PASS, sudo-доступ отсутствует. E2E выполнен на вручную установленном root-owned тестовом release, не через production installer. Конкурентная запись при ротации отдельно не проверялась. Статус релиза: implementation and integration verified, production deployment pending.

## 4.3.1 — граница доверия ICU, решение ещё не принято

Минимальный ctypes binding нельзя считать безопасным только по проверке root ownership основного .so и вызову u_getVersion после загрузки. dlopen рекурсивно загружает зависимости и выполняет constructors до возврата; абсолютный путь к libicuuc не фиксирует выбор всех зависимостей. Изменение os.environ после старта процесса не следует считать доказательством очистки состояния dynamic loader. ICU также имеет отдельную модель источников данных. Источники: https://man7.org/linux/man-pages/man3/dlopen.3.html и https://unicode-org.github.io/icu/userguide/icu_data/ . Это незакрытая граница проекта, не обнаруженная эксплуатация текущего healthcheck.

Для продолжения предлагается явно принять системный loader, Debian ICU/data и их транзитивные зависимости в доверенную базу debian13-managed-v1, определить проверяемые предпосылки процесса до загрузки и запретить пользовательские источники ICU data/plugins. Потребуются фиксированные реальные пути для обеих архитектур, политика системных symlinks, проверка доступности записи через ownership/mode/ACL и проверки подмены. Проверка loaded objects только после dlopen недостаточна. Без согласованной границы доверия binding не подключается; неподдерживаемая/неподтверждённая среда должна давать BLOCKED. Проверки root-доступа не заменяют эти доказательства.

Альтернативы: отдельный минимальный native-компонент с проверяемой сборкой/линковкой (потребует согласования нового артефакта) либо версионированная реализация UTS #46 с собственными таблицами (значительно больший объём аудита). Python standard idna не является заменой PHP intl. Никакой из вариантов сейчас не установлен и не активирован.

## 4.3.1A/4.3.1B — изоляция эксперимента

Предыдущая остановка не снята для production ICU loading: согласовано продолжить только offline-контракт и non-root harness. Рабочий helper.py, installer и sudoers не изменены; новый Python-модуль не импортируется privileged dispatch. Ни status=ok, ни lexical validation, ни PASS ABI harness не разрешают provisioning. Unknown/unsupported остаются BLOCKED, root не является доказательством полноты.

Эксперимент использует C report локальных headers и проверку ctypes layout до CDLL, явные signatures/suffix _76, bounded UTF-8 buffers и canaries, ICU errors, round-trip и общие PHP vectors. Оба probes запрещают root. Загрузка native-кода остаётся внутри непривилегированного subprocess с очищенным окружением и timeout. Reports и системные пути эксперимента не объявляются доказательством trust; production binding по-прежнему требует loader/dependency/data/ownership/ACL review и native проверок обеих архитектур. Данные пользователя о Debian ARM64 packages/symbols/ldd зафиксированы в tests/idna/README.md без объявления ABI PASS.

## 4.3.2 — trust assumptions и ограничения offline observers

Trust anchor `/` и все открываемые предки должны принадлежать UID 0 и не иметь group/other write. Доверенные regular files требуют nlink=1. Linux ACL xattr v2 разбирается через fd без внешних программ: access ACL проверяется с effective mask и сверяется с mode; default ACL проверяется отдельно на наследуемую запись не-владельцами. Неизвестные tags/форматы/несогласованность/ошибки доступа/unsupported ACL дают unknown, а не «ACL отсутствует». Только ENODATA трактуется как отсутствие ACL. Read/traverse ACL сами по себе не доказывают будущую изоляцию секретов: executor обязан отдельно назначить конечные права. Logs root:adm 0750 остаются целевой моделью, не разрешением переиспользовать существующий объект.

Требуется доверенный kernel/mount namespace и правдивые filesystem metadata. Root-владелец и проверенные permissions ограничивают обычные непривилегированные изменения, но не доказывают семантику произвольного backend или безопасность от злонамеренного root. Проверки metadata/ACL до/после и удержанные descriptors обнаруживают наблюдаемые изменения; они не дают атомарность или гарантию от ABA/изменений после последней проверки. Перед будущими изменениями нужны общий operation lock, повторный preflight и безопасные операции executor; внешние администраторы этот lock не обязаны соблюдать.

Deadline offline-модуля кооперативный: monotonic checks ограничивают дальнейшую работу и чтение, O_NONBLOCK исключает ожидание FIFO при случайной подмене. Отдельного worker/privileged transport пока нет; зависший kernel I/O не получает абсолютной гарантии завершения. До подключения к dispatch обязательны общий deadline/audit/lock и независимый client timeout по прежней policy. LOW о bounded streaming ICU harness остаётся открытым, harness здесь не используется.

Local NSS absence — только факт точного поиска в проверенных files при поддерживаемой nsswitch policy, не результат enumeration и не доказательство текущего состояния сторонних NSS caches/демонов. Неподдерживаемые source/action, malformed/ambiguous БД и races блокируют вывод. Не загружаются NSS modules или ICU. V2 остаётся offline, authoritative READY отсутствует; права sudo и установленный helper не меняются. Новые filesystem checks не разрешают configtest/reload и не подтверждают полноту Nginx/FPM includes.

## Security Review 4.3.2 — закрытие двух MEDIUM findings

Legacy alias absence больше не выводится из простого lower/removesuffix: учитываются PHP trim и порядок удаления suffix, а неподтверждённая каноникализация означает UNKNOWN. Неподтверждённый IDNA не обходится Python idna или новым ICU binding. Shared negative vectors защищают от ложного CLEAR для пробелов, controls, malformed labels и неоднозначных suffix.

ENODATA ACL теперь имеет значение только после проверки mount policy: root ext4 для persistent paths и строго определённый `/run` tmpfs transition. OverlayFS/NFS/XFS и любые неподтверждённые mounts дают UNKNOWN. Проверяется descriptor-associated mnt_id, а не только st_dev; проверяются mount root/point/parent, повторные devices/stacked records и изменение mountinfo. Existing leaf проверяется через O_PATH без I/O к device/FIFO/socket. Даже подтверждённая mount policy не даёт authoritative READY.

Граница доверия остаётся kernel procfs в доверенном mount namespace процесса. Mountinfo не является криптографической аттестацией происхождения root namespace: невидимую за границей namespace историю mount/bind нельзя восстановить из одного snapshot. Root namespace anchor должен быть доверенным до будущего privileged dispatch; root UID сам по себе этого не доказывает. Не предполагается защита от злонамеренного kernel/root, подделавшего procfs. Для non-root persistent transitions допуск пока отсутствует, поэтому отдельный whole-filesystem bind не может стать clear лишь из-за root=/ и уникального device. Правила fd/metadata races, внешнего deadline и повторного preflight сохраняются.

Debian VM positive/negative integration подготовлена отдельно и локально не запускалась на Debian. Реальный Laradock/OverlayFS probe дал filesystem_unsupported/UNKNOWN/BLOCKED. Fixtures моделируют ext4/tmpfs metadata, не легализуют реальную OverlayFS. Новый код не подключён к helper.py, sudoers или privileged dispatch.

## 4.3.3 — Configuration Trust без configuration execution

Новый observer читает только доверенные configuration files через прежний DescriptorTree/mount/ACL policy. Include paths ограничены фиксированными roots; traversal, environment/dynamic includes, непроверенные filesystem types, permissions и unsupported syntax не дают CLEAR. Исключение sites-enabled symlink узкое: root ownership/nlink=1 самого link, trusted parent, O_PATH mount/inode retention, только sites-available target, независимо проверенный regular file без hardlink/symlink. Link mode 0777 не считается доступом на запись к target; права parent обязательны. Другие symlinks, в том числе типичные Debian modules-enabled links за пределы root, остаются UNKNOWN. Modules не загружаются, load_module не разрешён даже в root-owned файле.

Проверка graph относится к поддержанным декларациям, а не к семантической корректности всей конфигурации или реально loaded services. Static/compiled modules, доверенность binaries, systemd/CLI configuration overrides, php.ini и сертификаты/ключи этим этапом не подтверждаются. Nginx locations/regex не исполняются; regex server names, неподтверждённые IDN и неоднозначные vhosts не дают доказанного отсутствия. FPM cap=4 — заявленный effective global value в поддержанном graph, не runtime measurement и не гарантия достаточной RAM. Новые managed pool settings не применяются к существующим pools.

В ответе только bounded typed checks/evidence и фиксированные reason codes. Текст конфигурации, secrets, arbitrary paths и raw exceptions не выводятся. Повторные listings выявляют изменение glob coverage даже без изменившихся directory timestamps. Metadata/graph rechecks не дают атомарный snapshot и не защищают от злонамеренного root/ABA; cooperative deadline не обещает прекращения uninterruptible kernel I/O. Прежние trust assumptions, внешний deadline/lock/audit и повторный preflight перед будущими изменениями остаются обязательными.

readiness всегда blocked, snapshot=null; privileged dispatch, ICU binding, configtest/reload и executor не подключены. Read-only Debian VM probe требует non-root, реальную mount policy и точные assertions; PASS обозначает только совпадение этих assertions. Положительные Debian 4.3.3 tests и независимый review ещё требуются, исторический PASS 4.3.2 не переносится на новый parser. Подготовка VM matrix описана в tests/helper/CONFIGURATION.md; production не изменяется.


## Managed MVP — принятие административных prerequisites

Согласовано доверять одному администратору подготовленного Debian 13 сервера, но не произвольному вводу PHP CLI или изменяемому web коду. Полный sudo у web не делает helper полноценной границей против этого пользователя; helper остаётся ограничением возможностей приложения. Сохраняются independent validation, IDN, изоляция, trusted paths/ACL, strict allowlist/protocol, controlled environment, deadlines/output limits, lock, fail-closed audit и контролируемый rollback.

Mandatory safety preconditions нельзя отключать: UNKNOWN/conflict блокируют исполнение. Administrative prerequisites — отдельно утверждённая область доверия root-owned managed profile, а не универсальная отметка «сервер безопасен». Каждое принятие относится к конкретным ресурсам/операциям, фиксирует baseline и проверяемые условия сохранения доверия. Нельзя разрешить всю /etc, произвольные modules/includes, неизвестный mount или writable socket directory одной общей оговоркой. Drift/ошибка чтения/неполнота применимого baseline блокируют действие. Утверждение администратора не заменяет проверки текущего конфликта, независимой валидации запроса или защиты записи.

Root ownership недостаточно: для profile и родителей проверяются тип, permissions, ACL, symlinks/hardlinks. Проверяются fingerprints и membership релевантных include directories, включая новые файлы/ссылки. Отпечатки не подтверждают происхождение. Явное административное обновление baseline требует повторного review затронутой области; никакого silent re-enrollment или --force. Diagnostic warnings допускаются лишь для заранее классифицированных необязательных наблюдений, не для ошибок mandatory checks.

Configtest/reload пока запрещены. До их допуска профиль должен явно включить проверенную цепочку binaries, modules, config/includes, PHP ini/extensions и service units/drop-ins/environment/entrypoints, необходимые для конкретной операции. Утверждение этой ограниченной системной доверительной базы заменяет требование универсально анализировать её программную семантику, но не проверки целостности и отсутствия непривилегированной записи. Только фиксированные команды/units без arbitrary paths, общий lock, audit/deadline и повторная проверка drift; reload после успешной validation, без исполнения кода сайта от root.

IDN остаётся обязательным: ARM64 PASS не заменяет amd64 verification и отдельное privileged ICU trust approval. Политика загрузки loader/dependencies/data должна быть явно утверждена. Технический долг bounded streaming harness остаётся условием его применения как защищённого transport. Документирование MVP не разрешает privileged binding/dispatch и не объявляет новые checks успешными.

## 4.3.3 managed smoke — сохранённые ограничения

Узкий administrative profile читается только из фиксированного root-owned regular file /etc/site-manager/managed-profile.json через DescriptorTree: ownership/mode/ACL/nlink/symlink/mount checks остаются обязательными. Host binding по доверенному /etc/machine-id и проверка excluded version paths не являются доказательством отсутствия произвольных masters; fixed-layout scope явно утверждает администратор. Profile read/validation/drift failure не превращается в CLEAR и не предоставляет executor/configtest authority. Неподдержанные requested PHP versions остаются UNKNOWN; исключённые версии не маркируются как observed absent. Snapshot/absence проверки повторяются перед response.

Новые managed sockets размещаются в root-owned /run/site-manager, а не в потенциально непривилегированном /run/php. Каталог заранее подготавливается администратором с root:root 0755 и проверенными ACL; parent_missing/untrusted_metadata не подавляются. Утилита не исправляет права автоматически. Старые sockets, службы и /run/php не меняются. Полная проверка будущей публикации/изоляции по-прежнему требуется executor.

worker_cpu_affinity разрешён только как literal auto. Простые ASCII labels исключаются из domain alias candidates по доказанной неэквивалентности, без именных whitelist; Unicode/Punycode и неоднозначности fail closed. Все новые результаты сохраняют readiness=blocked; конфигурация VM с отсутствующим process.max продолжает возвращать UNKNOWN для cap. Положительный smoke не даёт разрешения production execution.

## 4.3.4 — admission baseline и непривилегированный transport

Managed profile v2 — данные root-owned regular file по фиксированному пути, host-bound, без group/other writable mode/ACL/symlink/hardlink. Предел 32 KiB, files<=64, directories/links<=32, listings<=1024 имён при прежнем общем Budget. Пути baseline ограничены configuration roots утверждённых PHP masters/Nginx и четырьмя NSS/machine-id files. Все наблюдаемые dependencies обязательны; SHA-256, membership и точный symlink target проверяются против административно утверждённого baseline. Permissions/ownership/ACL проверяются текущей trust policy, не выводятся из hash. Digest не доказывает происхождение и не заменяет независимую проверку запроса.

Candidate generator в tests/helper/configuration_vm.py только печатает проект, prerequisites всегда false; не пишет системные файлы и не устанавливает profile. Администратор обязан проверить candidate до принятия. Missing/drifting/incomplete baseline, false prerequisite и недоступность файла остаются блокирующими. Исходные UNKNOWN/conflicts не превращаются в CLEAR из-за административного утверждения. Диагностическая классификация фиксирована кодом; произвольные новые checks по умолчанию mandatory, conflicts не понижаются до warnings.

PHP → Python transport выполняется от пользователя CLI, без sudo, isolated mode/cwd `/`, очищенное environment, no bytecode writes. Worker отвергает root, лимит stdin 8192, общий alarm 8 секунд; клиент timeout 12 секунд и combined stdout/stderr 65536 bytes с прекращением при превышении. Malformed/oversized/nonzero exit/timeout дают безопасный typed failure без raw stderr. Worker не создаёт subprocess, не меняет files и не запускает Nginx/FPM. Kernel uninterruptible I/O не получает абсолютной гарантии завершения; gateway ограничивает ожидание клиента обычным process timeout. Установленный v1 helper/audit/allowlist и sudoers не меняются.

### Configtest/reload policy — подготовлена, НЕ активна

Допуск после отдельного security approval и 4.3.5: только nginx и явно approved PHP master, фиксированные binaries/arguments/units; independent request validation, root-owned immutable templates, trusted configuration closure и module/ini/extension dependencies, units/drop-ins/environment, обновлённый baseline под общим operation lock. Одного текущего configuration baseline недостаточно: binary/native/service closure здесь не утверждён. Никаких arbitrary config paths, commands или auto-допуска load_module.

Перед будущим reload: повторный safety/profile/drift preflight под lock; backup и журнал подготовленных изменений; успешная bounded validation; только затем фиксированный service action. Invalid config, timeout/output limit, audit failure, drift или неизвестный dependency — отказ, без reload; восстановление только принадлежащих операции изменений по журналу. Процессы validation требуют отдельной process group и termination/kill/reap; site code нельзя выполнять от root. Эти операции сейчас отсутствуют в dispatch: admission.configtest_reload=UNKNOWN/security_approval_pending. amd64 IDN/ICU trust approval и gate 4.3.5 также безусловно закрыты. snapshot=null не разрешает повторное использование результата для записи.

## 4.4 — разрешена разработка, реальные mutations запрещены

4.3.5: READY TO IMPLEMENT EXECUTOR на baseline 6aad949 — архитектурное решение, не production approval. amd64 ICU trust approval и configtest/reload security approval остаются обязательными. Privileged dispatch v1 healthcheck-only, isolated ICU harness не получает privileged binding. Offline observers сохраняют BLOCKED, включая parent_missing; административная prerequisite не заменяет неизвестную safety precondition.

Новые executor/templates не импортируются рабочим helper. Test adapter находится только в tests и не выполняет OS operations. Шаблоны в checkout пока не являются root-owned installation: их независимая trusted installation/ownership/hash/version проверка обязательна до допуска. PHP production adapter всегда blocked и не вызывает sudo. Реальные filesystem/NSS mutations, subprocess configtest/reload, fsync journal и baseline CAS в production не включены.

Будущий adapter обязан сохранять existing DescriptorTree/mount/ACL/nlink checks и revalidate непосредственно перед write. Создание source/public должно быть exclusive, сначала restrictive root-owned, с final ACL/ownership после проверки binding; нельзя следовать подменённым paths. Установка user/group — фиксированные операции с корректным rollback только собственной identity и проверкой сторонних references/processes. Не загружать application code от root. Dependent отсутствующий document_root допускается только после отдельного доказательства parent dependency и проверки созданного descriptor, а не путём suppression UNKNOWN.

Audit не содержит payload/templates/raw exceptions. Отказ audit исключает successful response; committed transaction без подтверждённого finish блокирует новые операции до recovery. Backups/journal должны быть root-owned bounded regular files nlink=1; их безопасная disk persistence ещё не реализована. Нельзя считать unit simulation проверкой power loss, NSS races или service reload semantics. Неопределённая mutation/потерянный receipt/сторонний drift требуют administrative reconciliation, без --force, удаления чужих объектов или принятия нового baseline. Rollback не обещает атомарность сайта и не удаляет изменённые после создания файлы.

## 4.4 — durable adapters: границы допуска

Реализованы настоящие syscall/subprocess primitives, но `SystemAdapter` блокирует execution/recovery безусловным code gate; они не импортируются рабочим v1 helper и не доступны из PHP dispatch. Profile/ENV не открывают gate. Независимый authoritative preflight, amd64 ICU trust approval, fixed binary/native/service closure и проверка реального deployment остаются обязательными до activation. Текущий read-only response и mandatory UNKNOWN сохранены.

Mutation parent должен быть доверенным root-owned либо ранее созданным ресурсом операции с совпавшим fingerprint. Создание идёт под restrictive root metadata; перед delete обратная metadata phase замораживает own ancestors, чтобы непривилегированный владелец не мог менять directory entries между проверкой и unlink. Непустые directories/изменённые files/identity/ACL не удаляются. После частичного reload старые configs валидируются и reload выполняется до удаления UID. Pending metadata/CAS или неизвестный результат syscall блокирует дальнейшую автоматическую работу; backup/journal сохраняются для reconciliation.

Journal/backup/state ограничены 1 MiB на файл и общим Budget; storage inventory <=256 objects. Temp после аварии, dangling link, hardlink, unsafe mode/ACL/type — отказ, без auto-cleanup. Backup содержит также исходные shadow/gshadow **с чувствительными password hashes**: только root-owned 0600, не Git, не audit/JSON stdout. Hex — кодирование, не шифрование. Автоматический retention и удаление неизвестных backups не добавлены.

CAS требует общего operation lock у Site Manager и административных writers. Hash/mtime checks перед atomic replacement выявляют наблюдаемый drift, но не гарантируют exclusion hostile root вне lock. Это явная граница single-admin managed profile, не разрешение игнорировать drift. Baseline не переснимается автоматически; account files не заменяются целиком из backup.

До activation отдельно проверить dependency closure account tools (`login.defs`, defaults, shadow-maint hooks, backup/other side effects), configtest/reload и actual loaded-state postconditions. Native userdel/process/reference semantics и power-loss recovery не подтверждены unit fixtures. Linux process cleanup bounded, stdout/stderr ограничены, raw output не сохраняется; D-state/escaped processes не получают абсолютной гарантии завершения. Audit reopened per event, append + fsync, binding проверяется до записи; конкурентная logrotate по-прежнему требует отдельного теста. Настоящие root integration checks не выполнялись.

## 4.4 — authority к обязательному approval, не выданный approval

Pins icu/commands/execution в provisioning_authority.py остаются **None**. Ни root-owned manifest, ни успешная sudo-аутентификация, ни флаг VM не открывают mutations. Нужен отдельный reviewed code change после amd64 ABI/parity, privileged ICU trust и configtest/reload/account-tool authority. Hash manifest фиксирует одобренное содержание, не доказывает происхождение. Closure включает loaders/native deps/data/_ctypes/libffi, configs/modules/ini/units/drop-ins/hooks и отсутствие preload; формирование closure не автоматизировано новым auditor/parser.

ICU binding подготовлен для UTS #46 flags=62, UIDNAInfo 16/alignment4/offsets 0,2,3,4,8,12, versioned _76 symbols, runtime 76.1/Unicode16 и round-trip. Импорт ctypes/dlopen происходит только после verified authority; fixed canonical library path, без find_library или Python idna codec. Сам binding/ABI на amd64 этой сессией не проверен и не approved. Обязательность native harness/targeted review сохраняется; ARM64 PASS не переносится на amd64.

V2 bootstrap не импортирует модули из web working copy, не читает пользовательские templates/PHP и не принимает arbitrary operation/argv/path. Source-only loader проверяет fixed root-owned regular files nlink=1 и не использует bytecode cache. Отдельная независимая installation обязательна; основной PHP installer v2 helper не устанавливает. V1 audit defaults/protocol/allowlist сохранены. V2 request audit start/finish связан correlation ID, recovery дополнительно transaction_id; transaction audit помечен scope=transaction. Payload/config/shadow/raw stderr не логируются. Audit failure исключает successful response.

Authoritative proof не равен root access: unsupported syntax, malformed NSS/ACL/mount metadata, ambiguous aliases и baseline drift блокируют. Отсутствие descendant выводится только из доказанного отсутствия source; ancestor creation и ACL handoff повторно проверяются executor. Snapshot=null никогда не capability. CLI заменяет только явно сопоставленные unprivileged UNKNOWN при полном verified ready response; conflicts не снимаются. Lost response — unknown outcome, повторять create без проверки journal нельзя.

Вызовы native commands остаются внутренними этапами executor; прямых nginx.configtest/reload/php.fpm.configtest endpoints нет. Command authority повторно проверяется до validation/reload. Административные writers обязаны использовать общий lock; hostile root вне lock не входит в заявленную CAS-гарантию. Kernel D-state, account-tool side effects, actual loaded state и crash/reboot остаются обязательными VM/review предметами; успешный code integration их не доказывает. Root VM runner требует отдельную trusted установку и host-bound disposable marker, не меняет pins и не является production dispatch.

## Authority Policy v2 — Debian TCB (2026-12-09)

Согласованная модель managed single-admin Debian: packages, Python, ICU, glibc и штатный loader доверены; рекурсивная ELF/package closure исключена. Authority version=2 / policy=debian13-admin-v2 не меняет preflight wire policy. trusted_files проверяются descriptor-based по ownership/mode/ACL и canonical paths без hash; files/directories/links/absent фиксируют административные configs, modules selection, hooks и service units. Merged-/usr aliases проверяются явно; generated cache не хешируется, административные generated configs сохраняют drift control. Loader environment overrides/preload и runtime unit overrides блокируются.

Три pins остаются None и после отдельного review должны ссылаться на digest v2 manifest. Package происхождение — административная обязанность TCB, не новый runtime verifier. Collector выдаёт только UNKNOWN candidate; semantic administrative closure проверяет reviewer. Independent ICU IDNA/ABI, mandatory preflight, locking, journal/rollback, baseline CAS и isolation не изменены. Это решение заменяет прежние требования полной native dependency closure; readiness требует ручного verify и VM integration.

### Диагностика fixed process (4.4)

Существующий root:root 0600 helper-audit.jsonl принимает event=process с operation correlation, fixed action/reason, exit_code/signal/errno и stderr_bytes/truncated. В памяти удерживаются первые 4096 bytes stderr; в audit сохраняются только exact allowlisted безопасные сообщения, все остальные строки заменяются [redacted stderr], максимум 8 уникальных строк. Raw stdout, argv и exception text не записываются. Запись после cleanup использует отдельный bounded audit budget, не продлевая mutation; прежние descriptor/mode/ACL/nlink checks и fsync сохранены. Неизвестные ошибки могут иметь только redacted detail — это сознательная граница против утечки конфигураций/credentials.
