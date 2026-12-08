# PRODUCT

Самостоятельное CLI для Debian 13, облегчённая альтернатива панелям. Две точки входа server и site, общее ядро без Laravel. Первый production driver — Laravel; затем PHP, Static, Symfony, WordPress, SPA, Reverse Proxy. Создание, DNS и SSL независимы.


## Согласованный managed MVP

Ближайшая поставка ориентирована на один явно подготовленный single-admin Debian 13 сервер. web уже имеет административный sudo-доступ; Site Manager не является публичным multi-tenant API и не обещает изоляцию от администратора. Глобальный roadmap v0.1.0–v1.0.0 и назначение продукта сохраняются; меняются порядок и границы ближайших работ, а не долгосрочные версии.

Цель MVP — первый реальный Laravel-сайт: безопасный Infrastructure Executor, отдельная MariaDB database/user, Git deployment и SSL. Создание, DNS и SSL остаются независимыми; flat working copy без releases/shared/current для сайтов. Обязательны IDN, изолированный runtime user, source owner web, ограниченный доступ www-data и защита секретов. Git/Composer/Artisan и код сайта не исполняются от root.

Проверки разделяются на mandatory safety preconditions, administrative prerequisites и diagnostic warnings. UNKNOWN обязательной safety precondition блокирует исполнение. Административные предпосылки заранее фиксируются в root-owned managed profile с ограниченной областью доверия и проверкой изменений; это отдельный источник принятого доверия, не автоматический CLEAR наблюдателя. Warnings не доказывают безопасность и не отменяют обязательные ограничения. Blanket exceptions и --force не допускаются.

Универсальные parsers, расширение PHP inventory и общего системного аудита не являются условием MVP. Существующие observers сохраняются и переиспользуются. Конечные критерии завершения 4.3 и отложенные задачи определены в ROADMAP.md, границы доверия — SECURITY.md.
