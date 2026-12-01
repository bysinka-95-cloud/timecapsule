# Лабораторная работа №6. Масштабирование и балансировка нагрузки. Elastic Load Balancing, Amazon EC2 Auto Scaling

- **ФИО:** Nichita Bugaenco
- **Группа:** I-2402
- **Специальность:** Informatică
- **Уровень:** продвинутый (Часть 1 и Часть 2)
- **Репозиторий:** https://github.com/bysinka-95-cloud/timecapsule

## Постановка задачи

Требуется создать Application Load Balancer в двух публичных подсетях VPC из ЛР3 и группу Amazon EC2 Auto Scaling, которая держит от двух до четырёх серверов nginx в двух зонах. Серверы должны принимать HTTP только от балансировщика, а SSH только с `bastion`. Группа должна добавлять серверы при росте числа запросов и убирать их, когда запросов становится меньше. После работы учебные ресурсы нужно удалить.

Во второй части требуется перенести сессии приложения TimeCapsule из файлов на диске сервера в таблицу Amazon DynamoDB и запустить приложение в группе Auto Scaling за балансировщиком. Пользователь не должен терять вход, на какой бы сервер ни попал его запрос. Сервер `app-server` и его Elastic IP после переключения больше не нужны.

## Цель работы

Получить практические навыки распределения запросов между серверами с помощью Application Load Balancer и автоматического изменения числа серверов с помощью Amazon EC2 Auto Scaling по метрике CloudWatch. Получить навыки хранения сессий в Amazon DynamoDB и запуска приложения без состояния на нескольких взаимозаменяемых серверах.

## Параметры среды

| Параметр                   | Значение                                                                 |
| -------------------------- | ------------------------------------------------------------------------ |
| Регион                     | `eu-central-1` (Frankfurt)                                               |
| VPC                        | `timecapsule-dev-vpc` (`10.6.0.0/16`) из ЛР3                             |
| Подсети                    | `public-a` (`10.6.0.0/24`, `eu-central-1a`), `public-b` (`10.6.1.0/24`, `eu-central-1b`) |
| Обязательные теги          | `Name`, `Project` = `timecapsule`, `Environment` = `dev`, `Owner` = `bysinka_95`, `Lab` = `lab6` |
| **Часть 1**                |                                                                          |
| Security Group             | `lab6-alb-sg` (балансировщик), `lab6-web-sg` (серверы)                    |
| Целевая группа             | `lab6-tg`: `Instances`, HTTP:80, проверка `/health` каждые 10 с           |
| Балансировщик              | `lab6-alb`: `Application`, `Internet-facing`, listener HTTP:80            |
| Шаблон запуска             | `lab6-lt`: Amazon Linux 2023, `t3.micro`, nginx через `User data`         |
| Группа Auto Scaling        | `lab6-asg`: 2 / 2 / 4 серверов, политика target tracking, цель 50 запросов на сервер в минуту |
| **Часть 2**                |                                                                          |
| Таблица сессий             | `timecapsule-dev-sessions`: ключ `id` (String), `On-demand`, TTL `expires` |
| Политика и роль IAM        | `timecapsule-dev-app-sessions`, роль `timecapsule-dev-app-role`          |
| Образ                      | `timecapsule-dev-app-image` (`ami-06388f4178b584680`)                     |
| Шаблон запуска             | `timecapsule-dev-app-lt`: `t3.micro`, `timecapsule-dev-web-sg`, роль `timecapsule-dev-app-role` |
| Целевая группа             | `timecapsule-dev-tg`: HTTP:80, проверка `/health` каждые 10 с              |
| Балансировщик              | `timecapsule-dev-alb` с группой `timecapsule-dev-alb-sg`                  |
| Группа Auto Scaling        | `timecapsule-dev-asg`: 2 / 2 / 4 серверов, target tracking 50            |
| База данных                | `timecapsule-dev-rds` из ЛР5, имя `db.timecapsule.internal`              |

## Часть 1. Базовый уровень

### Задание 1. Балансировщик

**Security Group.** Я создал две группы в VPC `timecapsule-dev-vpc`. Группа `lab6-alb-sg` для балансировщика пропускает HTTP (80) из любого адреса. Группа `lab6-web-sg` для серверов пропускает HTTP (80) только от группы `lab6-alb-sg` и SSH (22) только от группы `timecapsule-dev-bastion-sg`. Поэтому к серверам нельзя обратиться напрямую из интернета, даже если у них есть публичный адрес.

![Группа балансировщика](img/lab6-alb-sg.png)

*Входящее правило `lab6-alb-sg`: HTTP (80) из `0.0.0.0/0`. Номер аккаунта закрыт.*

![Группа серверов](img/lab6-web-sg.png)

*Входящие правила `lab6-web-sg`: SSH (22) от `timecapsule-dev-bastion-sg`, HTTP (80) от `lab6-alb-sg`. Номер аккаунта закрыт.*

**Целевая группа.** Я создал целевую группу `lab6-tg`: тип целей `Instances`, протокол HTTP, порт 80, VPC `timecapsule-dev-vpc`. Проверка работоспособности обращается к пути `/health` каждые 10 секунд. Цель становится исправной после 2 успешных проверок подряд и неисправной после 2 неудачных. Цели при создании я не добавлял, их зарегистрирует группа Auto Scaling.

![Проверка работоспособности](img/lab6-tg-healthcheck.png)

*Вкладка `Health checks` группы `lab6-tg`: HTTP, путь `/health`, интервал 10 с, тайм-аут 5 с, пороги 2 и 2, код ответа 200. Целей пока нет. ARN закрыт.*

**Балансировщик.** Я создал балансировщик `lab6-alb` типа `Application Load Balancer` со схемой `Internet-facing`. Он работает в подсетях `public-a` (`eu-central-1a`) и `public-b` (`eu-central-1b`) с группой `lab6-alb-sg`. Listener принимает HTTP на порту 80 и передаёт все запросы в `lab6-tg`.

![Балансировщик](img/lab6-alb.png)

*Балансировщик `lab6-alb`: состояние `Active`, схема `Internet-facing`, две зоны, DNS-имя, listener `HTTP:80` → `lab6-tg`. ARN закрыт.*

**Проверка.** Я открыл в браузере DNS-имя балансировщика. Балансировщик ответил `503 Service Temporarily Unavailable`, потому что в целевой группе ещё нет ни одной исправной цели.

![Ответ 503](img/lab6-alb-503.png)

*Ответ балансировщика до запуска серверов: `503 Service Temporarily Unavailable`.*

### Задание 2. Группа Auto Scaling

**Шаблон запуска.** Я создал шаблон `lab6-lt`: образ Amazon Linux 2023 (`ami-0b03c2ca9a940f9ab`), тип `t3.micro`, пара ключей `bysinka_95-eu-central-1-keypair`. Подсеть в шаблоне не указана. В шаблоне есть сетевой интерфейс с `Auto-assign public IP: Enabled` и группой `lab6-web-sg`. Публичный адрес нужен серверу, чтобы при запуске скачать nginx из репозитория Amazon Linux: NAT Gateway в VPC нет. Группу безопасности я указал в сетевом интерфейсе, потому что AWS не разрешает задавать группы одновременно на уровне экземпляра и в сетевом интерфейсе. Тег `Name=lab6-web` и остальные обязательные теги шаблон добавляет каждому серверу. В поле `User data` я вставил скрипт из задания. Используется версия шаблона 2, она отмечена как версия по умолчанию.

![Шаблон запуска](img/lab6-lt-details.png)

*Вкладка `Instance details` шаблона `lab6-lt`: AMI, `t3.micro`, пара ключей, группа `lab6-web-sg`. Номер аккаунта закрыт.*

![Сетевой интерфейс](img/lab6-lt-network.png)

*Вкладка `Network interfaces`: `Auto-assign public IP: Enabled`, группа `sg-04f85ccf07ef1f4fd` (`lab6-web-sg`). Номер аккаунта закрыт.*

![Теги](img/lab6-lt-resource-tags.png)

*Вкладка `Resource tags`: пять тегов для экземпляров, `Name` = `lab6-web`, `Lab` = `lab6`. Номер аккаунта закрыт.*

![User data](img/lab6-lt-advanced.png)

*Вкладка `Advanced details`: только IMDSv2 (`V2 only (token required)`), скрипт `User data` устанавливает nginx и создаёт страницы `index.html` и `health`. Номер аккаунта закрыт.*

**Группа.** Я создал группу `lab6-asg` из шаблона `lab6-lt` (версия `Default`) в подсетях `public-a` и `public-b`. Группа регистрирует свои серверы в целевой группе `lab6-tg`. Я включил проверки ELB: тип проверки `EC2, ELB`, период ожидания после запуска 300 с. Размер группы: желаемое количество 2, минимум 2, максимум 4.

![Группа Auto Scaling](img/lab6-asg.png)

*Вкладка `Details` группы `lab6-asg`: `Desired capacity` 2, `Scaling limits` 2–4, шаблон `lab6-lt`, подсети в `eu-central-1a` и `eu-central-1b`, `Health check type: EC2, ELB`. ARN закрыты.*

**Политика.** Я добавил группе политику target tracking. Она следит за метрикой `Application Load Balancer request count per target` для `lab6-tg` и держит её около 50 запросов в минуту на один сервер. Новый сервер учитывается в метрике через 300 с после запуска. Политика сама создала в CloudWatch две тревоги: `AlarmHigh` и `AlarmLow`.

![Политика](img/lab6-asg-policy.png)

*Вкладка `Automatic scaling`: политика `Target Tracking Policy`, `request count per target at 50`, прогрев 300 с, уменьшение группы включено.*

**Исправные цели.** Группа запустила два сервера, по одному в каждой зоне. Серверы запустились в 19:26:48, прошли проверку балансировщика и перешли в состояние `healthy`.

![Исправные цели](img/lab6-tg-healthy.png)

*Вкладка `Targets` группы `lab6-tg`: две цели `lab6-web` в состоянии `Healthy`, `eu-central-1b` и `eu-central-1a`. ARN закрыт.*

**Ответы серверов.** Я обновил страницу балансировщика несколько раз. Отвечали два разных сервера: `ip-10-6-1-83` в зоне `eu-central-1b` и `ip-10-6-0-242` в зоне `eu-central-1a`. Балансировщик по очереди передаёт запросы обоим серверам. Привязка сессий (`Target group stickiness`) выключена.

![Два сервера](img/lab6-two-servers.png)

*Два ответа по одному DNS-имени балансировщика: `ip-10-6-1-83` (`eu-central-1b`) и `ip-10-6-0-242` (`eu-central-1a`).*

### Задание 3. Нагрузка

Я запустил скрипт нагрузки из задания на своём компьютере около 19:39. Скрипт десять минут подряд отправлял запросы балансировщику.

**Тревоги.** Метрика `RequestCountPerTarget` выросла с 0 примерно до 288 запросов в минуту на сервер к 19:42. Это почти в 6 раз больше цели 50. Тревога `AlarmHigh` срабатывает, когда метрика больше 50 в 3 точках из 3 за 3 минуты. Она перешла в состояние `ALARM` в 19:45:53. Тревога `AlarmLow` срабатывает, когда метрика меньше 37,5 в 15 точках за 15 минут. Во время нагрузки она была в состоянии `OK`.

![Тревоги](img/lab6-alarms.png)

*Раздел `CloudWatch` → `Alarms`: `AlarmHigh` в состоянии `In alarm` (`RequestCountPerTarget > 50 for 3 datapoints within 3 minutes`), `AlarmLow` в состоянии `OK` (`< 37.5 for 15 datapoints within 15 minutes`).*

![График метрики](img/lab6-alarm-graph.png)

*Страница тревоги `AlarmHigh`: график `RequestCountPerTarget` поднимается выше линии 50 с 19:40 и держится около 288. Полоса состояния под графиком показывает переход из `OK` (зелёный) в `ALARM` (красный) около 19:46. Метрика из пространства `AWS/ApplicationELB`, статистика `Sum`, период 1 минута. ARN закрыты.*

На вкладке `History` видна вся история тревоги `AlarmHigh`. Тревогу создала политика в 19:31:10. В 19:31:53 тревога перешла из `Insufficient data` в `OK`. В 19:45:53 она перешла из `OK` в `ALARM` и в ту же секунду выполнила действие: вызвала политику target tracking группы `lab6-asg`. В 19:54:53 тревога вернулась в `OK`. Метрика превысила 50 около 19:40, а тревога сработала примерно через 4–5 минут. Метрики балансировщика попадают в CloudWatch с задержкой, и тревоге нужны 3 полные минутные точки подряд.

![История тревоги](img/lab6-alarm-history.png)

*Вкладка `History` тревоги `AlarmHigh`: создание в 19:31:10, `Insufficient data → OK` в 19:31:53, `OK → In alarm` и вызов политики в 19:45:53, `In alarm → OK` в 19:54:53. На графике за 3 часа видно, что метрика держалась около 288, затем упала примерно до 144 и около 19:51 до 0. ARN политики закрыт.*

На графике за 3 часа видно, что после запуска двух новых серверов метрика упала примерно с 288 до 144 запросов в минуту на сервер. Поток запросов не изменился, но теперь он делился на 4 цели вместо 2. Около 19:51 скрипт закончил работу, и метрика упала до 0.

**Рост группы.** В 19:45:53 тревога `AlarmHigh` вызвала политику, и она изменила желаемое количество серверов с 2 на 4. В 19:46:03 группа запустила два новых сервера: `i-0ca2d387d2a34c31a` и `i-068a1d48e3c79e9a7`. Пока шёл прогрев, их состояние было `Waiting for instance warmup`. Затем все 4 цели перешли в состояние `healthy`, по две в каждой зоне.

![Activity: рост](img/lab6-activity-up.png)

*Вкладка `Activity` группы `lab6-asg`: в поле `Cause` указано, что тревога `AlarmHigh` в состоянии `ALARM` вызвала политику, и она изменила желаемое количество с 2 на 4. Ниже первые два сервера, запущенные при создании группы (0 → 2). ARN закрыт.*

![Четыре цели](img/lab6-tg-4.png)

*Вкладка `Targets` во время нагрузки: 4 цели в состоянии `Healthy`, по две в `eu-central-1a` и `eu-central-1b`. ARN закрыт.*

**Уменьшение группы.** После окончания нагрузки метрика упала ниже 37,5, и тревога `AlarmLow` перешла в состояние `ALARM`. Группа убрала серверы по одному:

- В 20:08:05 политика изменила желаемое количество с 4 на 3. Группа выбрала для удаления сервер `i-08b8876b3aa214d32` (`eu-central-1b`).
- В 20:09:26 политика изменила желаемое количество с 3 на 2. Группа выбрала для удаления сервер `i-06d66d0fa63bdc75b` (`eu-central-1a`).

Перед удалением сервер снимается с балансировщика и ждёт завершения текущих запросов (`Connection draining`). Группа удалила по одному серверу в каждой зоне, поэтому в каждой зоне остался один сервер. Нагрузка закончилась около 19:51, а первый сервер группа начала удалять примерно через 17 минут.

![Activity: уменьшение](img/lab6-activity-down.png)

*Вкладка `Activity`: два удаления по тревоге `AlarmLow` (4 → 3 в 20:08 и 3 → 2 в 20:09), состояние `Connection draining in progress`. Ниже запуски по тревоге `AlarmHigh` в состоянии `Successful`. Счётчик `Desired capacity` вверху страницы показывает старое значение 4, страница не была обновлена. ARN закрыт.*

### Завершение Части 1

Я удалил группу `lab6-asg`, её серверы удалились вместе с ней. Тревоги target tracking удалились вместе с политикой группы. Затем я удалил балансировщик `lab6-alb`, целевую группу `lab6-tg`, шаблон `lab6-lt` и группы безопасности `lab6-web-sg` и `lab6-alb-sg`. Группы безопасности можно удалить только после того, как удалены серверы и балансировщик, которые их используют.

## Часть 2. Продвинутый уровень

До этой работы приложение работало на одном сервере `app-server`. Вложения уже хранились в S3, данные — в RDS. На диске сервера оставались только сессии пользователей. Поэтому сначала я перенёс сессии в DynamoDB, а затем запустил приложение в группе Auto Scaling.

### Задание 4. Сессии в DynamoDB

**Таблица.** Я создал таблицу `timecapsule-dev-sessions`: ключ `id` типа String, без ключа сортировки, режим `On-demand`. Затем я включил TTL по атрибуту `expires`. Имена ключа и атрибута совпадают со значениями по умолчанию в `Aws\DynamoDb\SessionHandler`, который использует вариант `open_capsules_php_functional`.

![Таблица сессий](img/lab6-sessions-table.png)

*Вкладка `Settings` таблицы `timecapsule-dev-sessions`: `Partition key` `id (String)`, `Capacity mode` `On-demand`, состояние `Active`, элементов пока нет. ARN закрыт.*

![TTL](img/lab6-sessions-ttl.png)

*Раздел `Time to Live (TTL)`: состояние `On`, атрибут `expires`.*

**Политика.** Я создал политику `timecapsule-dev-app-sessions`. Она разрешает только `GetItem`, `PutItem`, `UpdateItem` и `DeleteItem` и только для таблицы `timecapsule-dev-sessions`. Политику я прикрепил к роли `timecapsule-dev-app-role`. Теперь у роли две политики: `timecapsule-dev-app-s3` из ЛР4 и новая.

![Политика сессий](img/lab6-sessions-policy.png)

*Политика `timecapsule-dev-app-sessions` в формате JSON: четыре действия DynamoDB для одной таблицы. Номер аккаунта закрыт.*

![Роль приложения](img/lab6-app-role.png)

*Вкладка `Permissions` роли `timecapsule-dev-app-role`: политики `timecapsule-dev-app-s3` и `timecapsule-dev-app-sessions`. ARN закрыты.*

**Изменения в коде.** В файле `src/bootstrap.php` функция `start_session()` раньше вызывала `session_save_path()`, и PHP хранил сессии файлами в `storage/sessions/`. Я заменил этот вызов регистрацией обработчика DynamoDB до вызова `session_start()`:

```php
function start_session(): void
{
    $table = config('SESSION_TABLE');
    if ($table) {
        Aws\DynamoDb\SessionHandler::fromClient(
            new Aws\DynamoDb\DynamoDbClient(['region' => config('AWS_REGION', 'eu-central-1')]),
            ['table_name' => $table]
        )->register();
    } else {
        session_save_path(ROOT_DIR . '/storage/sessions');
    }
    session_name('timecapsule_session');
    // ...
    session_start();
}
```

- `register()` вызывает `session_set_save_handler()`. После этого PHP читает и записывает сессию через DynamoDB.
- Ключей доступа в коде нет. `DynamoDbClient` получает временные учётные данные роли сервера, как `S3Client` в ЛР4.
- Имя таблицы задаётся в `.env` переменной `SESSION_TABLE`. В `.env.example` я добавил строку `SESSION_TABLE=timecapsule-dev-sessions`.
- Если `SESSION_TABLE` не задана (локальный запуск, Docker), сессии остаются файлами.

AWS SDK for PHP уже был установлен в ЛР4, поэтому новые библиотеки не понадобились.

**Выпуск версии.** Я закоммитил изменения (`c4343aa Add support for DynamoDB sessions store`) и отправил их в GitHub. На `app-server` я добавил в `.env` строку `SESSION_TABLE=timecapsule-dev-sessions`. Затем я выпустил версию скриптом `deploy.sh` из ЛР2. Скрипт забрал коммит из GitHub, проверил библиотеки и перезапустил PHP-FPM.

![Выпуск версии](img/lab6-deploy.png)

*Вывод `./deploy.sh` на `app-server`: обновление `8c04d04..c4343aa`, изменены `.env.example` и `src/bootstrap.php`, `Nothing to install`, PHP-FPM перезапущен.*

**Сессия в таблице.** Я вошёл в приложение и открыл таблицу через `Explore table items`. В таблице появился один элемент:

- ключ `id` имеет вид `timecapsule_session_<идентификатор сессии>`;
- атрибут `data` содержит данные сессии, в том числе CSRF-токен;
- атрибут `expires` равен `1796081109`, это 30 ноября 2026 года, 23:25:09 UTC.

Срок жизни сессии — 1440 секунд (24 минуты), это значение настройки PHP `session.gc_maxlifetime`. Обработчик продлевает срок при каждой записи сессии.

![Сессия в таблице](img/lab6-session-item.png)

*Результат `Explore table items`: один элемент сессии. Идентификатор сессии в ключе (значение cookie) и CSRF-токен в атрибуте `data` закрыты. Атрибут `expires` используется для TTL.*

### Задание 5. Приложение в группе Auto Scaling

**Образ.** Из `app-server` я создал образ `ami-06388f4178b584680` с именем `timecapsule-dev-app-image`, как в тексте задания. Образ я создал после выпуска версии с DynamoDB и после изменения `.env`. Поэтому серверы из образа сразу хранят сессии в таблице. В образе есть код, библиотеки, `.env`, настройки nginx и PHP-FPM.

![Образ](img/lab6-ami.png)

*Образ `timecapsule-dev-app-image` в состоянии `Available`, создан 30 ноября 2026 года в 23:05 UTC. Номер аккаунта закрыт.*

**Шаблон запуска.** Я создал шаблон `timecapsule-dev-app-lt`:

- образ `timecapsule-dev-app-image`, тип `t3.micro`, моя пара ключей;
- сетевой интерфейс с `Auto-assign public IP: Enabled` и группой `timecapsule-dev-web-sg`;
- `IAM instance profile` `timecapsule-dev-app-role`.

Группа `web-sg` та же, что у `app-server`. Группа `timecapsule-dev-rds-sg` из ЛР5 пропускает к базе именно её, поэтому новые серверы подключаются к RDS без новых правил. Публичный адрес нужен серверам, чтобы обращаться к S3 и DynamoDB: NAT Gateway в VPC нет. Поле `User data` пустое, всё нужное уже есть в образе.

![Шаблон приложения](img/lab6-app-lt-details.png)

*Вкладка `Instance details` шаблона `timecapsule-dev-app-lt`: образ `ami-06388f4178b584680`, `t3.micro`, группа `sg-02abac58eeac51074` (`timecapsule-dev-web-sg`). Номер аккаунта закрыт.*

![Сетевой интерфейс шаблона](img/lab6-app-lt-network.png)

*Вкладка `Network interfaces`: `Auto-assign public IP: Enabled`, группа `timecapsule-dev-web-sg`. Номер аккаунта закрыт.*

![Профиль роли](img/lab6-app-lt-advanced.png)

*Вкладка `Advanced details`: `IAM instance profile` `timecapsule-dev-app-role`, `User data` пустое. ARN закрыты.*

**Целевая группа и балансировщик.** Я создал целевую группу `timecapsule-dev-tg` так же, как в задании 1: тип `Instances`, HTTP:80. Проверка обращается к пути `/health` приложения каждые 10 секунд. Этот путь выполняет запрос к базе, поэтому цель исправна, только если сервер может работать с базой. Балансировщик `timecapsule-dev-alb` типа `Internet-facing` работает в подсетях `public-a` и `public-b`. Его группа `timecapsule-dev-alb-sg` пропускает HTTP (80) из интернета. Listener HTTP:80 передаёт запросы в `timecapsule-dev-tg`. Привязка сессий (`Target group stickiness`) выключена: она не нужна, потому что сессии хранятся в DynamoDB.

![Проверка целевой группы](img/lab6-app-tg-healthcheck.png)

*Вкладка `Health checks` группы `timecapsule-dev-tg`: путь `/health`, интервал 10 с, пороги 2 и 2, код 200. ARN закрыт.*

![Балансировщик приложения](img/lab6-app-alb.png)

*Балансировщик `timecapsule-dev-alb`: `Active`, `Internet-facing`, подсети в `eu-central-1a` и `eu-central-1b`, listener `HTTP:80` → `timecapsule-dev-tg`, `Target group stickiness: Off`. ARN закрыт.*

**Группа Auto Scaling.** Я создал группу `timecapsule-dev-asg` из шаблона `timecapsule-dev-app-lt` в подсетях `public-a` и `public-b`. Параметры те же, что в задании 2: проверки `EC2, ELB`, период ожидания 300 с, размер 2 / 2 / 4, политика target tracking с целью 50 запросов в минуту на сервер. Группа запустила два сервера, по одному в каждой зоне. Оба сервера прошли проверку `/health`.

![Группа приложения](img/lab6-app-asg.png)

*Вкладка `Details` группы `timecapsule-dev-asg`: `Desired capacity` 2, `Scaling limits` 2–4, шаблон `timecapsule-dev-app-lt`, две подсети, `Health check type: EC2, ELB`. ARN закрыты.*

![Политика группы приложения](img/lab6-app-asg-policy.png)

*Политика target tracking: `Application Load Balancer request count per target at 50`, прогрев 300 с, уменьшение группы включено.*

![Исправные серверы приложения](img/lab6-app-tg-healthy.png)

*Вкладка `Targets` группы `timecapsule-dev-tg`: два сервера `timecapsule-dev-app` в состоянии `Healthy`, в `eu-central-1b` и `eu-central-1a`. ARN закрыт.*

**Остановка `app-server`.** Я остановил `app-server`, отвязал от него Elastic IP `3.71.138.68` и освободил этот адрес. Затем я изменил группу `timecapsule-dev-web-sg`. Раньше правило HTTP (80) пропускало запросы из `0.0.0.0/0`. Консоль не разрешает заменить в существующем правиле диапазон адресов на группу, поэтому я удалил старое правило и добавил новое. Теперь HTTP (80) разрешён только от группы `timecapsule-dev-alb-sg`, а SSH (22) — только от `timecapsule-dev-bastion-sg`.

![Остановленный app-server](img/lab6-app-stopped.png)

*`app-server` (`i-0f8f3bf66312927af`, `10.6.0.81`) в состоянии `Stopped`, поле `Elastic IP addresses` пустое. ARN закрыт.*

![Освобождение Elastic IP](img/lab6-app-eip.png)

*Сообщение `Elastic IP addresses released` для адреса `3.71.138.68`.*

![Группа серверов приложения](img/lab6-app-sg.png)

*Входящие правила `timecapsule-dev-web-sg`: HTTP (80) от `sg-082bcc9de523ae0eb` (`timecapsule-dev-alb-sg`), SSH (22) от `sg-0f940fe1f05476e80` (`timecapsule-dev-bastion-sg`). Номер аккаунта закрыт.*

**Проверка.** Я открыл приложение по DNS-имени балансировщика, вошёл и обновил страницу несколько раз. Страницы отдавали разные серверы: `ip-10-6-1-143` в `public-b` и `ip-10-6-0-226` в `public-a`. Вход сохранялся на обоих серверах, страница `My capsules` показывала мои капсулы. Сервер, который не создавал сессию, нашёл её в DynamoDB.

![Сервер в eu-central-1b](img/lab6-app-served-by-1.png)

*Приложение по адресу `timecapsule-dev-alb-502632086.eu-central-1.elb.amazonaws.com`, пользователь вошёл, `Served by ip-10-6-1-143`.*

![Сервер в eu-central-1a](img/lab6-app-served-by-2.png)

*Та же страница после обновления: пользователь всё ещё вошёл, `Served by ip-10-6-0-226`.*

### Задание 7. Архитектура и решение

Я обновил схему из ЛР5:

- Пользователи обращаются к балансировщику `timecapsule-dev-alb` через Internet Gateway.
- Балансировщик передаёт запросы серверам группы `timecapsule-dev-asg` в `public-a` и `public-b`.
- Серверы работают с RDS по TLS, с S3 и с таблицей сессий DynamoDB от имени роли `timecapsule-dev-app-role`.
- SSH к серверам возможен только с `bastion`.
- `app-server` и его Elastic IP со схемы убраны.
- Образ и шаблон показаны отдельно как источник серверов группы.

Исходный файл схемы — `docs/architecture-lab6.drawio`.

![Архитектура](img/architecture.png)

*Архитектура TimeCapsule после ЛР6: балансировщик, группа Auto Scaling в двух зонах, RDS, S3 и DynamoDB.*

Решение о хранении сессий записано в [ADR-0005](../adr/0005-session-storage.md). В нём сравниваются три варианта: хранение на сервере с привязкой сессий, таблица в RDS и DynamoDB. Выбран DynamoDB.

## Ответы на контрольные вопросы

### Вопросы из заданий

**1. Какой ответ вернул балансировщик и почему? Зачем ему подсети в двух зонах?**

Балансировщик вернул `503 Service Temporarily Unavailable`. Listener передаёт запросы в `lab6-tg`, но в этой группе нет ни одной исправной цели, поэтому запрос некуда передать. Application Load Balancer требует подсети минимум в двух зонах. В каждой зоне работает свой узел балансировщика, поэтому при отказе одной зоны балансировщик продолжает принимать запросы и передаёт их серверам в другой зоне.

**2. Чем группа Auto Scaling отличается от целевой группы? Почему в шаблоне нет подсети?**

Целевая группа — это список адресатов балансировщика. Она проверяет цели и говорит балансировщику, каким серверам можно передавать запросы. Группа Auto Scaling управляет самими серверами: запускает их из шаблона, держит нужное количество, заменяет неисправные и регистрирует их в целевой группе. Подсеть в шаблоне не указывают, потому что её выбирает группа. Группа распределяет серверы между `public-a` и `public-b`, и один шаблон подходит для обеих зон.

**3. Сколько серверов запустила группа и почему не больше четырёх? Почему метрика упала после запуска новых серверов, хотя запросов не стало меньше? Почему группа добавляет серверы быстрее, чем убирает?**

Под нагрузкой группа запустила 2 новых сервера, всего стало 4. При 288 запросах в минуту на сервер для цели 50 политике нужно было около 12 серверов. Но максимальный размер группы равен 4, и больше группа не запускает. Метрика `RequestCountPerTarget` — это число запросов к балансировщику, разделённое на число исправных целей. Когда целей стало 4 вместо 2, тот же поток запросов делится на вдвое большее число серверов, и метрика падает примерно вдвое. На графике она упала с 288 до 144. Тревога `AlarmHigh` срабатывает через 3 минуты, а `AlarmLow` — через 15 минут, и политика убирает серверы постепенно. Нехватка серверов сразу замедляет ответы пользователям, а лишний сервер стоит лишь немного денег. Кроме того, медленное уменьшение не даёт группе удалять и снова запускать серверы при коротком спаде нагрузки.

**4. Почему сессии нельзя оставить в файлах, когда серверов несколько? Зачем Node.js нужен `initialized: true`?**

Файл сессии лежит на диске того сервера, который её создал. Балансировщик передаёт следующий запрос любому исправному серверу, и другой сервер этого файла не видит, поэтому пользователь теряет вход. Кроме того, группа удаляет и заменяет серверы, и файлы пропадают вместе с ними. Пакет `connect-dynamodb` при запуске сам проверяет и создаёт таблицу (`DescribeTable`, `CreateTable`). Параметр `initialized: true` отключает эту проверку, поэтому роли хватает четырёх действий из политики, и `AccessDeniedException` не возникает.

**5. Почему Elastic IP больше не нужен? Почему у всех серверов группы одинаковые `.env` и секреты? Что станет с проверкой `/health`, если базу остановить?**

Пользователи обращаются к балансировщику по его DNS-имени, а не к серверу. Серверы группы появляются и удаляются, и закреплять за ними постоянный адрес не нужно. Адреса узлов балансировщика AWS назначает сам. Все серверы запускаются из одного образа и должны работать с одной базой, одним бакетом и одной таблицей сессий, поэтому `.env` у них одинаковый. Если сменить пароль, нужно создать новый образ и заменить серверы. Если базу остановить, `/health` начнёт отвечать 500. Тогда все цели станут `unhealthy`, а группа с проверками ELB начнёт заменять серверы, хотя новые серверы тоже не пройдут проверку. На практике я этого не проверял.

### Вопросы раздела «Контрольные вопросы»

**1. Как проходит запрос от браузера до базы и таблицы сессий?**

1. Браузер получает адреса узлов балансировщика по DNS-имени и отправляет HTTP-запрос через Internet Gateway.
2. Балансировщик передаёт запрос исправному серверу группы по частному адресу. Группа `web-sg` пропускает его, потому что он пришёл от `alb-sg`.
3. На сервере nginx передаёт запрос PHP-FPM.
4. `start_session()` читает сессию из DynamoDB запросом `GetItem` по HTTPS с учётными данными роли.
5. Приложение подключается к `db.timecapsule.internal`. Это имя Route 53 разрешает в адрес RDS в `private-a`, а группа `rds-sg` пропускает соединение от `web-sg`. Соединение идёт по TLS.
6. В конце запроса сессия сохраняется в таблицу (`UpdateItem`), а ответ возвращается через балансировщик.

**2. Чем проверка балансировщика отличается от проверки группы Auto Scaling?**

Балансировщик каждые 10 секунд отправляет запрос `GET /health`. После двух неудач он перестаёт передавать серверу запросы, но сам сервер не трогает. Группа по умолчанию проверяет только состояние экземпляра EC2: работает ли он и прошёл ли системные проверки. С включёнными проверками ELB группа учитывает и мнение балансировщика: неисправный сервер она удаляет и запускает вместо него новый. Первые 300 секунд после запуска группа не учитывает проверки, чтобы сервер успел загрузиться.

**3. Что произойдёт при отказе зоны `eu-central-1a`?**

Балансировщик перестанет использовать узел и цели в `eu-central-1a` и продолжит работать через `eu-central-1b`. Группа заменит потерянный сервер новым сервером в `public-b`. Сессии в DynamoDB и файлы в S3 не пострадают: эти сервисы хранят данные в нескольких зонах. Но база RDS работает только в `eu-central-1a` (Single-AZ). Поэтому `/health` будет отвечать ошибкой, и приложение не будет работать, пока базу не восстановят в `private-b` и не изменят запись CNAME, как описано в ADR-0004. Чтобы приложение пережило отказ зоны само, нужен RDS Multi-AZ.

## Вывод

В ходе работы я создал Application Load Balancer `lab6-alb` в двух зонах и группу Auto Scaling `lab6-asg` с серверами nginx. Серверы принимали HTTP только от группы балансировщика и SSH только от `bastion`. Балансировщик распределял запросы между серверами в зонах `eu-central-1a` и `eu-central-1b` и передавал их только исправным целям.

Под нагрузкой метрика `RequestCountPerTarget` выросла примерно до 288 запросов в минуту на сервер. Политика target tracking через тревогу `AlarmHigh` увеличила группу с 2 до 4 серверов, то есть до максимума. После окончания нагрузки тревога `AlarmLow` сработала примерно через 17 минут, и группа вернулась к двум серверам, убирая по одному серверу в каждой зоне. Работа показала, что группа растёт быстро, а уменьшается медленно и осторожно. После работы я удалил все ресурсы с префиксом `lab6-`.

Во второй части я перенёс сессии приложения TimeCapsule в таблицу DynamoDB `timecapsule-dev-sessions`. Для этого понадобилось изменить одну функцию и добавить одну переменную в `.env`. Доступ к таблице сервер получает через роль с четырьмя разрешёнными действиями, без ключей доступа. После этого на дисках серверов не осталось данных пользователей. Из образа `app-server` я создал шаблон, а группа `timecapsule-dev-asg` запустила по нему два сервера в разных зонах за балансировщиком `timecapsule-dev-alb`. Разные серверы отдавали страницы одному пользователю, и вход сохранялся. `app-server` остановлен, его Elastic IP освобождён, а серверы принимают HTTP только от балансировщика.

## Список использованных источников

1. Лекция «Масштабирование и балансировка нагрузки».
2. Elastic Load Balancing User Guide: What is an Application Load Balancer? — URL: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/introduction.html
3. Elastic Load Balancing User Guide: Health checks for Application Load Balancer target groups. — URL: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/target-group-health-checks.html
4. Elastic Load Balancing User Guide: CloudWatch metrics for your Application Load Balancer. — URL: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/load-balancer-cloudwatch-metrics.html
5. Amazon EC2 User Guide: Launch templates. — URL: https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-launch-templates.html
6. Amazon EC2 Auto Scaling User Guide: Use Elastic Load Balancing to distribute traffic across the instances in your Auto Scaling group. — URL: https://docs.aws.amazon.com/autoscaling/ec2/userguide/autoscaling-load-balancer.html
7. Amazon EC2 Auto Scaling User Guide: Target tracking scaling policies. — URL: https://docs.aws.amazon.com/autoscaling/ec2/userguide/as-scaling-target-tracking.html
8. Amazon EC2 Auto Scaling User Guide: Health checks for instances in an Auto Scaling group. — URL: https://docs.aws.amazon.com/autoscaling/ec2/userguide/ec2-auto-scaling-health-checks.html
9. Amazon EC2 Auto Scaling User Guide: Configure termination policies. — URL: https://docs.aws.amazon.com/autoscaling/ec2/userguide/ec2-auto-scaling-termination-policies.html
10. Amazon CloudWatch User Guide: Using Amazon CloudWatch alarms. — URL: https://docs.aws.amazon.com/AmazonCloudWatch/latest/monitoring/CloudWatch_Alarms.html
11. Elastic Load Balancing Pricing. — URL: https://aws.amazon.com/elasticloadbalancing/pricing/
12. Amazon DynamoDB Developer Guide: What is Amazon DynamoDB? — URL: https://docs.aws.amazon.com/amazondynamodb/latest/developerguide/Introduction.html
13. Amazon DynamoDB Developer Guide: Using time to live (TTL) in DynamoDB. — URL: https://docs.aws.amazon.com/amazondynamodb/latest/developerguide/TTL.html
14. AWS SDK for PHP Developer Guide: Using the DynamoDB session handler. — URL: https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/service_dynamodb-session-handler.html
15. Elastic Load Balancing User Guide: Sticky sessions for your Application Load Balancer. — URL: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/sticky-sessions.html
16. Amazon EC2 User Guide: Create an Amazon EBS-backed AMI. — URL: https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/creating-an-ami-ebs.html
17. Amazon EC2 User Guide: Elastic IP addresses. — URL: https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/elastic-ip-addresses-eip.html
