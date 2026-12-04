# Component Console

## Пакет

Composer-пакет `triangle/console`, PHP `^8.4.1`. Сохраняй совместимость CLI-команд с Triangle Engine и Symfony Console/Process.

## Проверки

```sh
composer lint
composer test
composer check
```

Скрипты определены в `composer.json`: `lint` проверяет синтаксис PHP, `test` запускает `tests/run.php`, `check` вызывает оба скрипта. CI дополнительно валидирует Composer, устанавливает зависимости и выполняет аудит.

## Ограничения

Не вводи команды проверок, которых нет в Composer или CI. Изменения CLI-контракта сверяй с вызывающими кодом и тестами.
