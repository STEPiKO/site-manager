# 4.4 — executor contract / failure injection

Только **simulation**, non-root, без системных mutations и без approvals. MemoryAdapter находится в tests, не устанавливается с helper, не является заменой DescriptorTree/NSS/ACL adapters. Успех simulation не разрешает privileged execution.

В существующем Laradock на macOS:

```sh
make check PHP_VERSION=8.4
make workspace PHP_VERSION=8.4
# Далее внутри workspace84, от laradock:
python3 -m unittest discover -s tests/helper -p 'test_*.py'
python3 -m unittest discover -s tests/installer -p 'test_*.py'
python3 -I -B tests/executor/smoke.py
exit
```

На отдельной Debian VM из checkout, **от web, без sudo**:

```sh
python3 -m unittest discover -s tests/helper -p 'test_executor.py'
python3 -I -B tests/executor/smoke.py
php8.4 vendor/bin/phpunit --filter ExecutorContractTest
php8.4 bin/site create пример.рф --driver=laravel --php=8.4 --dry-run --json
php8.4 bin/site create пример.рф --driver=laravel --php=8.4 --json
```

Unit suite ожидает PASS; standalone smoke — exit 0 и три simulation=true. PHP test проверяет фактическую Python orchestration, parity infrastructure paths/identity и YAML round-trip. Оба CLI smoke сейчас ожидают exit 1/BLOCKED, execution_supported=false, read_only=true. У dry-run execution=null, без dry-run execution.status=blocked. Fixtures не создают sandbox/site/system objects; предсуществующие объекты представлены только в памяти.

## Recovery contract

Journal: internal operation ID, independently validated Parameters, digest fixed resource plan, baseline backup token, ordered receipts, pending intent, reload flag, baseline CAS intent/result, terminal state. Будущий adapter хранит это независимо от PHP release в root-owned trusted runtime data; atomic replace + fsync файла/каталога обязательны. Общий helper lock охватывает новый authoritative preflight и весь transaction/recovery; Budget ограничивает шаги/bytes/deadline. Root-owned journal/backup не принимается от PHP. Template/version drift требует ручного recovery, не переинтерпретации старого журнала.

Каждое create сначала journal intent, затем exclusive mutation с recheck, затем durable receipt. MutationRejected допустим только при доказанном отсутствии side effect. Иные ошибки при pending intent или baseline CAS — recovery_required без угадывания результата и удаления объектов. После получения receipt rollback удаляет только идентичный объект операции, в обратном порядке. Непустой/изменённый/чужой объект не удаляется. Lost receipt и changed template требуют отдельной административной reconciliation, автоматический import/recapture запрещён. Unresolved journal блокирует новые операции. Повторный recovery terminal journal не повторяет создание.

После validation идут fixed reload, точный baseline delta/CAS и audit. Baseline backup сохраняется; сторонний drift не принимается. Commit journal без завершённого audit остаётся unresolved. После частичного reload rollback удаляет собственные configs, затем требует validation/reload восстановленной конфигурации, затем baseline restore. Ошибка recovery оставляет journal/backup. Audit не содержит Parameters, templates или raw exceptions. Основной Budget не используется как разрешение безграничного rollback: recovery имеет отдельный ограниченный бюджет.

**Не реализовано / до включения обязательно:** реальные descriptor-based mutation adapters и durable journal; OS lock/audit wiring; bounded process groups для утверждённых configtest/reload; postcondition/loaded-state verification; controlled NSS delta (включая сопутствующие account files), реальный baseline compare-and-swap и crash/reboot recovery; trusted independent packaging/templates; amd64 ICU trust approval; отдельный security approval и VM integration. Нельзя называть memory rollback доказательством power-loss durability.

Missing document_root parent пока остаётся UNKNOWN. Будущий authoritative adapter должен доказать доверенность существующего source parent и отсутствие source; затем проверять созданные parent descriptors перед каждым зависимым directory create. Это dependency contract, не blanket подавление parent_missing. Existing offline observer не изменён и не выдаёт READY.

## Продолжение 4.4 — real adapters, gates закрыты

Добавлены реальные filesystem, local account commands, bounded subprocess, durable store и baseline CAS adapters. Они не подключены к CLI/helper; SystemAdapter имеет безусловный activation refusal. Ранее перечисленные компоненты больше не только интерфейсы, но их реальная root/VM интеграция и approvals ещё не завершены. Тестирование выполняет разработчик: `make verify PHP_VERSION=8.4`. Текущие новые tests агентом не запускались.

Metadata передаётся конечным владельцам отдельной журналируемой фазой после создания restrictive root-owned дерева. Перед rollback owned ancestors замораживаются root:root 0700; после снятия configs выполняется восстановительный reload **до удаления UID**. Незавершённый metadata transition остаётся recovery_required. Storage использует bounded strict JSON, O_NOFOLLOW/nlink/mode checks, fsync и atomic replacement; нераспознанные crash temps не удаляются.

Non-root VM сценарий и отложенная privileged acceptance matrix: [DEBIAN_VM.md](DEBIAN_VM.md). Сценарий не открывает approvals и не устанавливает helper.
