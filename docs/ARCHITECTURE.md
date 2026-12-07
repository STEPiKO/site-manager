# ARCHITECTURE

Console → Inspector → ProcessRunner/FileReader → локальные адаптеры. Constructor DI позволяет подменить инфраструктуру. Сейчас только чтение, без контейнера зависимостей. Дальнейшие application services разделяются по операциям; configuration objects и DTO должны появиться вместе со строгой схемой конфигурации. Symfony Lock, Filesystem, Finder, YAML, Twig и Monolog установлены, но пока не задействованы.

Результаты представлены InspectionResult, сайт — SiteConfiguration. ConfigurationRepository читает строгую YAML-схему без загрузки объектов. Monolog используется для событий завершения; stderr позволяет внешнему сборщику сохранять журнал без записи инфраструктуры самим CLI.
