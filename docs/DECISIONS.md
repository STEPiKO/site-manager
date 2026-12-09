# DECISIONS

Используется существующий dependency lock. Laravel не является зависимостью ядра. Недоступность источника — unavailable, а не фиктивный успех. Секреты YAML не выводятся. Изменения существующей инфраструктуры только после явного плана. Nginx: sites-available/sites-enabled, conf.d; default 444; Laravel public/index.php — единственная точка PHP; перед применением nginx -t. FPM pools ondemand, socket /run/php/php<version>-fpm-<site-id>.sock; учитывать глобальный process.max=4 на версию. MariaDB: отдельная БД/пользователь, экранирование wildcard в GRANT. Redis ACL ограничивает prefix, запрещает FLUSHDB/FLUSHALL и административные команды.

Установка использует явно выбранный Git commit и непривилегированную сборку Composer без scripts/plugins. Root распаковывает только снимок архива с обычными файлами/каталогами и не запускает PHP приложения. Предыдущая версия сохраняется, но переключение не атомарно. Discovery — ограниченный статический анализ с явной достоверностью; декларации не трактуются как состояние работающих служб.

0.3.0: привилегированный код отделён от PHP releases. Независимый Python stdlib helper принимает только три фиксированные read-only операции; строгий JSON v1 и фиксированные argv. Sudoers распространяется как неактивируемый PASSWD-пример. Audit не содержит исходного запроса и вывода программ. Доверие к root-конфигурациям и системным пакетам остаётся необходимым; полный sudo web пока исключает полноценную границу безопасности пользователя.

Security review NOT READY: configtest исключены из API до отдельной trust policy. Healthcheck не читает системные конфигурации и не запускает процессы. Audit перенесён с непроверяемого syslog destination в фиксированный проверяемый root-owned файл с fail-closed поведением. Общий deadline и ограниченный обход заменяют раздельные частичные лимиты.

Этап 4.1: runtime user/group и pool name — `sm_` + первые 24 hex SHA-256 нормализованного ASCII-домена (27 символов). Нормализация: trim/lowercase/удаление одного завершающего DNS dot. Пользователь не может выбрать чужой runtime identity; допустимо только вычисленное имя. Полный hash не нужен для Linux name/socket length; 96-bit suffix снижает вероятность коллизии, но не доказывает её отсутствие. Любая занятая identity/pool/socket — conflict, автоматического переименования или усыновления ресурсов нет.

Максимум 250 байт домена оставляет место для `.yaml` в NAME_MAX=255. Unicode/IDN не преобразуются; требуется ASCII/punycode. Document root — ограниченный относительный путь или `.`, без точечных/скрытых компонентов, traversal и абсолютных путей. Laravel строго public; PHP root configurable; Static запрещает PHP. Все сайты flat /var/www/{domain}; releases/shared/current не вводятся.

План описывает web как source owner, отдельного nologin runtime user/group, read-only source access с write только Laravel storage/bootstrap/cache, public-root ACL www-data с исключением .git/.env/ключей/секретов, runtime/log directories, Nginx/FPM и YAML registration. Это намерения, не готовые шаблоны/ACL и не исполняемые изменения. Для PHP/Static writable source paths по умолчанию отсутствуют. Пользовательский document root ещё не сохраняется старой YAML-схемой: план предупреждает о необходимости отдельного расширения схемы до executor. Старые YAML-файлы не изменяются.

IDN: прежнее ограничение ASCII-only ввода этапа 4.1 заменено DomainName через ext-intl. Нормализация Unicode/Punycode, регистра и одной DNS-точки даёт общий canonical ASCII; смежные Unicode control/format characters, URL/порты/wildcard/traversal/injection и некорректный Punycode отклоняются. SHA256 naming остаётся `sm_` + 24 hex от canonical ASCII. Проверки DNS выполняются после IDNA: label <=63, domain <=253 байта; registry filename требует domain <=250; Unix socket <108 байт. Unicode используется только как представление, не как новый infrastructure path. Legacy ресурсы не мигрируются автоматически.

ext-intl добавлен как обязательная platform dependency (`*`) в composer.json/lock. Laradock: PHP/ext-intl 8.4.28, ICU 74.2; composer update --lock --no-install --no-scripts --no-plugins обновил только content-hash и platform, версии/состав пакетов не изменены. Production PHP 8.4 обязан иметь ext-intl: до deployment администратор проверяет `/usr/bin/php8.4 --ri intl` и Composer check-platform-reqs. Автоматической установки расширений нет. Отсутствие intl не заменяется самодельным Punycode или тихим ASCII fallback. Production в рамках задачи не проверялся и не менялся.

Security review 4.1/4.1.1: разрешение document_root='.' отменено для новых сайтов; legacy отсутствие document_root остаётся unspecified, без миграции и без изменения path. Корень новых сайтов всегда отдельный подкаталог, Laravel строго public. Старую схему расширяем необязательным полем, а не неявно меняем семантику legacy YAML.

Непроверяемые категории «private keys/configuration secrets» в Access operation заменены конкретными basename patterns `.git`, `.env`, `.env.*`, `*.key`, `*.pem`. Будущий executor должен проверять эти patterns в каждом компоненте public subtree (без следования symlinks); это дополнительное ограничение, НЕ гарантия отсутствия секретов: секрет может иметь любое имя. Нельзя считать deny rules или успешную lexical validation разрешением публикации.

До любых изменений executor обязан под блокировкой повторить авторитетную проверку canonical/real paths, типов, ownership/permissions и каждого symlink-компонента, исключить пересечение public root с private/writable/runtime деревьями и TOCTOU, обеспечить ACL www-data только на public subtree и минимальный traverse предков без чтения source root. Runtime read/write и deploy ownership разделяются; публичное содержимое и секреты должны быть изолированы по размещению. Без этих доказательств операции не исполняются. Executor на текущем этапе отсутствует.

Registry absent больше не выводится из read=null. Found/invalid блокируют создание конфликтом, unavailable — unknown, оба состояния препятствуют готовности плана; никогда не перезаписываем недоступный ресурс как «несуществующий».

Этап 4.2: имя site create вводится до executor, но команда всегда read-only. Не добавляем --force, --execute или обход unknown. READY/BLOCKED определяется неизменёнными preconditions; для текущего консервативного planner обязательные unknown означают BLOCKED даже на визуально свободном сервере. READY протестирован через отдельный SitePlanner fake, не через ослабление проверки production.

Мастер спрашивает только отсутствующие обязательные domain/driver/PHP. Default document_root=public применяется моделью. --json и --quiet принудительно исключают prompts; non-TTY тоже не спрашивает. PHP choices берутся из существующего inventory, а не из установки пакетов. Явный поддерживаемый --php позволяет диагностировать blocked plan при недоступных binary probes. Статусы input/operational/plan разделены exit codes 2/1/0, JSON-контракт новой команды версионируется отдельно без изменения протокола helper.

4.3.1: использована предусмотренная заданием остановка при необоснованной безопасности ICU binding. Не расширять доверенную базу неявно: требуется решение о Debian loader/ICU/dependency/data trust до реализации. Отсутствие ICU 76.1 в Laradock отдельно ограничивает верификацию: доступна только ICU 74.2 ARM64, проверка совместимой сигнатуры не доказывает target ABI/IDNA parity. Замена Python idna, fallback на другую ICU и запуск PHP application от root не допускаются. v2, debian13-managed-v1 и обновлённые пути остаются проектом; рабочий dispatch по-прежнему только v1 helper.healthcheck.

4.3.1A/B: после согласования границ реализация разделена на offline v2 и non-root ABI harness. Старый gateway и privileged dispatch не расширяются. У v2 строгая отдельная схема и лимиты; пока нет probes, readiness=blocked, snapshot=null, evidence=[]. Python A-label lexical acceptance не приравнивается к IDNA success: unknown до допуска независимой ICU-валидации. Не использовать Python idna и не разрешать fallback ICU 74.2. Изменения infrastructure proposal: Nginx .conf с legacy conflict detection; logs root:adm 0750. PASS экспериментального harness остаётся лишь одним из свидетельств для будущего trust review.

4.3.2: для NSS выбран bounded parser доверенных passwd/group при строго local-files nsswitch policy вместо getent/libc enumeration; это избегает загрузки неподтверждённых modules и позволяет отличать доказанное локальное отсутствие от ошибки. Дубли names/IDs и unsupported initgroups/actions не принимаются. Для ACL выбран Linux POSIX xattr v2 через descriptors, с проверкой effective mask/default ACL; fallback на одни mode bits при ошибке запрещён. Все существующие target resources конфликтуют, даже принадлежащие ожидаемому владельцу; не реализуется импорт/reuse.

Типизированное evidence v2 расширено только наблюдением present/absent с source/resource, без сырых данных и ложного snapshot token. Совместимость evidence=[] сохранена; status=ok не означает готовность. Unicode legacy aliases без approved ICU дают unknown. Диагностический root-доступ не закрывает configuration coverage, NSS unsupported или races. Рабочий dispatch и privileged ICU остаются отключены; 4.3.2 требует независимого review до следующей интеграции.

Security Review 4.3.2: production mount policy не расширяется ради локального Docker. Первый поддерживаемый persistent backend — root ext4; отдельные persistent mounts требуют будущего review и пока unknown. Допустимый системный переход — только `/run` tmpfs (либо отсутствие перехода с root ext4). mnt_id/fdinfo + mountinfo и inode checks совместны; ENODATA без filesystem trust недостаточна. История bind root namespace не восстанавливается полностью из mountinfo, поэтому его provenance остаётся отдельной trust assumption перед privileged dispatch.

Legacy ASCII normalization совпадает с PHP DomainName; suffix stripping выполняется до trim/lowercase и case-sensitive. Распознавание неоднозначных/невалидированных имён fail-closed, даже если это добавляет unknown для нерелевантных файлов. Сначала предотвращаем ложный CLEAR; импорт, переименование и ослабление IDNA не добавляются.

4.3.3: Configuration Trust реализован как ограниченный offline parser, а не nginx -T/php-fpm -tt/configtest и не универсальная эмуляция. Unknown directive/context, modules, incomplete include coverage и неподтверждённые aliases fail closed. Поддержка sites-enabled links — узкая проверяемая exception с независимым target traversal; общий запрет symlinks не отменён.

FPM global overrides учитываются по явному порядку includes/assignments. Glob разрешён для самостоятельных pool sections, без global overrides: locale-dependent ordering не объявляется доказанным. Повтор pool не эмулируется как native merge; он UNKNOWN. Конфликты listen проверяются внутри master и между 8.4/8.5. process.max=4 ограничивает master, а не каждый pool независимо; сумму max_children не используем как запрет, RAM остаётся unknown. Managed pool proposal фиксирует ondemand/4/30s/500/256M с required_process_max=4 и cross-language regression coverage.

Для glob coverage добавлена повторная descriptor-based сверка directory entries: inode timestamps сами по себе недостаточны. V2 evidence получает два явных configuration sources без сырого содержимого. Source compatibility и strict schema сохраняются; readiness=blocked не зависит от числа clear checks. Подключение privileged dispatch и native/binary trust остаётся за пределами 4.3.3.


## Переход к функциональному managed MVP

Согласован single-admin managed Debian 13 профиль вместо расширения универсального Linux-аудита. Глобальный roadmap v0.1.0–v1.0.0 не меняется. Приоритет после конечного gate 4.3: Infrastructure Executor → MariaDB → Git deployment → SSL → первый Laravel-сайт.

Приняты три категории: mandatory safety preconditions, administrative prerequisites и diagnostic warnings. UNKNOWN обязательной проверки остаётся блокирующим. Принятая административная предпосылка хранится отдельно от фактического observer state в root-owned декларативном profile с конкретной областью доверия, baseline и drift detection. Принятие существующей системной конфигурации администратором возможно без универсального parser, но не является разрешением на непроверенные target conflicts, unsafe paths или произвольное выполнение. Blanket exceptions, --force и преобразование UNKNOWN в CLEAR запрещены.

Существующие observers сохраняются; разрешены только минимальные исправления и адаптация к одному утверждённому layout, необходимые для критериев ROADMAP. Расширение PHP inventory, parsers и системного аудита прекращается. Отсутствие неподключённой PHP-версии задаётся узкой административной областью профиля с проверкой drift, а не новым универсальным inventory. Это не доказывает отсутствие произвольных процессов за пределами профиля; такие конфигурации не поддерживаются MVP.

Закрытие 4.3 означает reviewed admission contract для executor, не реализацию executor и не автоматическое разрешение мутаций. Изоляция, IDN, независимая валидация, trusted paths, lock, audit, backup/rollback и non-root application execution остаются обязательными. Конечный список из пяти acceptance criteria зафиксирован в ROADMAP; задачи сверх него уходят в backlog, если не выявлен конкретный safety blocker этого списка.

Ограниченный scope 4.3.3: поддержать только worker_cpu_affinity auto и доказанно неэквивалентные single-label ASCII aliases; не расширять универсальную грамматику. Для новых pools выбрать /run/site-manager под управлением root, без изменения /run/php или существующей инфраструктуры. Создание/восстановление directory — administrative prerequisite, не операция текущего этапа.

Отсутствующие PHP versions учитывать через узкий server-bound root-owned offline_configuration profile; не строить package/process inventory. Excluded versions сохраняют UNKNOWN с административной причиной, проверяемое противоречие в fixed config path блокирует scope. Сравнение sockets относится только к утверждённому набору masters. Этот профиль не объявляется полным admission profile: dependency baseline/configtest approval относятся к последующим критериям 4.3. Положительный VM smoke обязан проверять реальный UNKNOWN process.max, а не исправлять сервер ради зелёного отчёта.

4.3.4: минимальный profile v2 фиксирует только необходимый config/NSS baseline, directory membership и exact link targets, с явными административными prerequisites. Полный package inventory, универсальные parsers и новый audit не создаются. Старый v1 profile совместим для scope observations, но baseline admission требует v2. Любая неполнота/ошибка остаётся UNKNOWN, baseline не обновляется автоматически. Candidate — проект с false prerequisites, не auto-enrollment и не свидетельство происхождения.

Интеграция CLI выполняется через отдельный non-root ProcessPreflightGateway, поскольку рабочий privileged dispatch запрещено расширять до 4.3.5. V1 и wire schema v2 неизменны; категории вычисляются локально по фиксированным общим правилам, новый check считается mandatory. JSON CLI получает additive preflight/categories, старые conflicts и UNKNOWN сохраняются. Snapshot остаётся null, все execution/native-IDN/configtest approval gates закрыты. Checkout smoke не означает готовность упаковки/установки нового worker; installer на этом этапе не меняется.

## 4.3.5 / 4.4 — разделение допуска разработки и активации

Security Review baseline `6aad949`: **READY TO IMPLEMENT EXECUTOR**. Архитектурный gate 4.3.5 закрыт; будущая реализация executor не является prerequisite для разрешения её начать. Отдельно остаются обязательными amd64 ICU trust approval, configtest/reload authority и approval реального execution. Никаких новых stages, blanket exceptions или преобразования UNKNOWN в CLEAR.

Executor orchestration реализуется в независимом Python helper component, без подключения к v1 dispatch. PHP передаёт только SiteParameters; root-side fixed resources/paths/templates вычисляются заново. На первом шаге adapter только в tests, mutations только in-memory. Рабочий PHP SiteExecutor — BlockedSiteExecutor, без sudo/process; интерфейс не принимает PHP-generated operation plan. CLI dry-run никогда не вызывает executor. JSON получает additive execution=null/blocked, без изменения старых типов.

Journal intent предшествует mutation; receipt привязывает объект к операции. Потеря receipt или неопределённый baseline CAS не оправдывают удаление по совпавшему имени. Recovery останавливается и блокирует следующие операции. Baseline меняется по CAS только на точный delta собственных подтверждённых действий, а не recapture всей машины. Terminal audit обязателен; committed без finish остаётся unresolved. Digest фиксированного плана защищает от автоматического reinterpretation журнала после изменения templates. Persisted journal/backup и kernel mutation adapters ещё требуют реализации/проверки — память fake не доказывает filesystem durability.

## 4.4 — двухфазные metadata и cooperative baseline CAS

Реальные filesystem writes создают дерево с restrictive root metadata. Передача source владельцу web и runtime каталогов runtime identity выполняется после создания дерева отдельной write-ahead phase; rollback сначала замораживает ancestors. Причина: непосредственный chown каждого parent при создании допускал бы непривилегированную подмену names во время следующих root mutations. Незавершённая phase не считается безопасно выполненной: recovery_required, без автоматического угадывания ownership.

Durable journal/state/backup хранятся независимо от PHP releases в fixed root-owned operations directory. Orphan/temp/непроверенный объект блокирует новую операцию; автоматического удаления нет. CAS — проверенный exact own delta и atomic profile replace под общим lock; административные writers обязаны участвовать в lock. Absolute CAS против hostile root не обещается. Account rollback выполняется через fixed inverse operations с проверкой rows, не переписыванием passwd/shadow backup. Recovered services возвращаются к старой конфигурации до удаления UID.

System adapter остаётся недостижим через production dispatch и имеет безусловный activation refusal. Новые non-root integration tests выполняют настоящие filesystem calls только в TemporaryDirectory; native account commands заменены fixture runner. Это позволяет проверять durable primitives без открытия approvals и не выдаёт simulation за root integration.

## 4.4 — отдельный fixed v2 endpoint и reviewed authority pins

V1 healthcheck не расширяется mutating операциями. V2 endpoint ограничен preflight/create/recover и независимо устанавливается root-owned; PHP gateway использует только fixed argv и bounded stdin/stdout. Native configtest/reload доступны только внутри executor после authority verification, не отдельными remote operations. Не добавляются sudoers wildcard/NOPASSWD rules.

Чтобы административный manifest сам не выдавал себе approval, authority checksum фиксируется в коде отдельно для ICU, commands и execution. Pins остаются None до обязательных reviews. Mutable managed config baseline и immutable native closure разделены: собственные vhosts/pools изменяются только через existing CAS, не требуют blanket recapture и не блокируют второй сайт из-за неподвижной directory membership в authority.

Readiness=ready теперь поддерживается v2 codec, но требует проверенных gate checks и сохраняет snapshot=null. Root повторяет preflight перед записью. Предыдущий blanket execution blocker заменён проверяемым admission; пока approvals отсутствуют, результат остаётся blocked. Отсутствие нового helper сохраняет legacy local planning; недоступность установленного helper не маскируется fallback. Неопределённый execution transport не считается доказательством отсутствия изменений.

## Authority Policy v2 — Debian TCB (2026-12-09)

Принято: Debian packages/Python/ICU/glibc/loader входят в TCB managed single-admin сервера. Причина: полная recursive native closure дублировала package manager/loader и блокировала завершение v0.4.0. Следствие: package binary updates не требуют повторного file hashing; административные конфигурации и точки расширения сохраняют drift/metadata контроль. Компрометация root/package supply chain вне модели. Подробный контракт — SECURITY.md, Authority Policy v2.


## Site Manager Lite — управление сайтами (2026-12-09)

Решения complex executor выше заменены для активного workflow: Debian и root-owned
системные конфигурации доверены одному администратору. Новый endpoint установлен
в существующей проверенной PHP release, использует ext-intl и Symfony Process;
старый v1 Python healthcheck остаётся неизменным. Отдельная копия vendor/новый installer
helper не нужны. Не используются authority/pins/profiles/baseline/ICU ctypes.

Выбран один исполнитель с flock, файловыми backups и обычным try/restore. Причина —
простое обслуживание стандартного Debian без собственной системы безопасности.
Следствия: crash требует ручного восстановления; побочные эффекты useradd и новые
каталоги не откатываются автоматически; custom configs и legacy registrations
не импортируются. Ненужный UID после remove сохраняется до ручного завершения
старых процессов и удаления администратором. Изменение driver/domain — новый сайт.


## Application Deployment — стандартные процессы и существующий lock (2026-12-09)

Принято расширить SiteManager dispatch отдельным application service под прежним
lock, сохранив YAML SiteConfiguration для domain/driver/PHP. Root-only JSON state и
secrets вне source позволяют не вводить пароли в registry и не ломать старые readers.
Отдельный маленький non-root bin/site-data нужен только для streaming SQL transfer;
в нём используется Symfony Process и штатный MariaDB client, не SQL parser.

Git/Composer/npm запускаются web, Artisan и фоновые задачи — runtime UID. Git host
key pinning выполняет администратор в стандартном SSH known_hosts; read-only право
deploy key задаётся Git provider. Laravel repository должен поддерживать отдельные
cache/persistent Redis credentials и ports: env check проверяет фактическую config
от runtime UID, а приложение не патчится скрыто при deployment.

Сохраняется flat working copy: migrations/import/clear и обновление кода не имеют
автоматического rollback. Partial failure оставляет backups и sites.pending для
ручной сверки. Это ограничение явно сообщается, вместо нового transaction framework.
