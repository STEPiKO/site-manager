# ARCHITECTURE

Console → Inspector → ProcessRunner/FileReader → локальные адаптеры. Constructor DI позволяет подменить инфраструктуру. Сейчас только чтение, без контейнера зависимостей. Дальнейшие application services разделяются по операциям; configuration objects и DTO должны появиться вместе со строгой схемой конфигурации. Symfony Lock, Filesystem, Finder, YAML, Twig и Monolog установлены, но пока не задействованы.

Результаты представлены InspectionResult, сайт — SiteConfiguration. ConfigurationRepository читает строгую YAML-схему без загрузки объектов. Monolog используется для событий завершения; stderr позволяет внешнему сборщику сохранять журнал без записи инфраструктуры самим CLI.

Presentation отделён в ResultRenderer: получает InspectionResult и использует SymfonyStyle/Table. Сбор системных данных остаётся в Inspector/Discovery; renderer не выполняет инфраструктурные операции. JSON сериализуется отдельно от человекочитаемого вывода.

ServiceProbe собирает runtime/startup без изменения служб. Discovery использует readlink только для сопоставления деклараций enabled, не для выполнения или загрузки пользовательского кода. Старые JSON-поля сохранены, детализация добавляется отдельными полями.

PrivilegeGateway принимает типизированный PrivilegeRequest и возвращает PrivilegeResponse. Production adapter использует Symfony Process с фиксированным argv sudo -n/python3 -I/helper.py и JSON stdin; FakePrivilegeGateway используется unit-тестами. Ответы ограничены размером и схемой, timeout/nonzero/malformed различаются. Inspector получает gateway через constructor DI и добавляет helper-проверки в diagnostics doctor без удаления старых JSON-полей. Helper распространяется независимо и не входит в production bundle PHP.
