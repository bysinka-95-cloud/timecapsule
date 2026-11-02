# Лабораторная работа №5. Облачные базы данных. Amazon RDS

- **ФИО:** Nichita Bugaenco
- **Группа:** I-2402
- **Специальность:** Informatică
- **Уровень:** продвинутый (Часть 1 и Часть 2, задания 1–12)
- **Репозиторий:** https://github.com/bysinka-95-cloud/timecapsule

## Постановка задачи

Требуется создать учебную базу Amazon RDS for PostgreSQL в приватных подсетях VPC из ЛР3. Подключаться к базе должны только серверы приложения. Требуется создать реплику для чтения, смоделировать случайное удаление данных и вернуть данные восстановлением на момент времени. После работы учебные ресурсы нужно удалить.

Во второй части требуется перенести базу приложения TimeCapsule с сервера `db-server` в RDS, переключить на неё приложение через Route 53 и удалить `db-server`. Базу нужно останавливать каждый вечер по расписанию EventBridge Scheduler, чтобы ограничить расходы.

## Цель работы

Получить практические навыки работы с управляемой базой данных Amazon RDS: группа подсетей, ограничение сетевого доступа через Security Group, подключение по TLS, реплика для чтения, резервные копии и восстановление на момент времени (point-in-time recovery). Получить навыки переноса данных между базами PostgreSQL, переключения приложения через DNS и автоматизации действий AWS по расписанию от имени роли IAM.

## Параметры среды

| Параметр                   | Значение                                                                 |
| -------------------------- | ------------------------------------------------------------------------ |
| Регион                     | `eu-central-1` (Frankfurt)                                               |
| VPC                        | `timecapsule-dev-vpc` (`10.6.0.0/16`) из ЛР3                             |
| Security Group серверов    | `timecapsule-dev-web-sg` из ЛР3 (у `web-server` и `app-server`)          |
| Обязательные теги          | `Name`, `Project` = `timecapsule`, `Environment` = `dev`, `Owner` = `bysinka_95`, `Lab` = `lab5` |
| **Часть 1**                |                                                                          |
| Группа подсетей            | `lab5-db-subnets`: `private-a` (`10.6.10.0/24`), `private-b` (`10.6.11.0/24`) |
| Security Group базы        | `lab5-rds-sg`                                                            |
| Учебная база               | `lab5-db`: PostgreSQL 18.6, `db.t4g.micro`, `gp3` 20 ГиБ, `eu-central-1a` |
| Реплика                    | `lab5-db-replica`, `eu-central-1b`                                       |
| Восстановленная копия      | `lab5-db-restore`                                                        |
| Веб-сервер                 | `timecapsule-dev-web` (`10.6.0.104`), клиент `psql` 16.15                |
| **Часть 2**                |                                                                          |
| Группа подсетей            | `timecapsule-dev-db-subnets`: `private-a`, `private-b`                   |
| Security Group базы        | `timecapsule-dev-rds-sg`                                                 |
| База приложения            | `timecapsule-dev-rds`: PostgreSQL 16.15, `db.t4g.micro`, `gp3` 20 ГиБ, `eu-central-1a`, Single-AZ |
| Сервер приложения          | `timecapsule-dev-app` (`10.6.0.81`), Elastic IP `3.71.138.68`            |
| Запись DNS                 | `db.timecapsule.internal`: CNAME на endpoint `timecapsule-dev-rds`      |
| Политика и роль IAM        | `timecapsule-dev-rds-stop`, `timecapsule-dev-scheduler-role`             |
| Расписание                 | `timecapsule-dev-rds-nightly-stop`: `0 23 * * ? *`, `Europe/Chisinau`    |

## Часть 1. Базовый уровень

### Задание 1. Размещение и доступ к базе

**Группа подсетей.** В консоли RDS я создал группу подсетей `lab5-db-subnets` в VPC `timecapsule-dev-vpc`. В группу входят две приватные подсети из ЛР3: `private-a` в зоне `eu-central-1a` и `private-b` в зоне `eu-central-1b`. У этих подсетей нет маршрута в интернет.

![Группа подсетей](img/lab5-db-subnets.png)

*Группа подсетей `lab5-db-subnets`: подсети `10.6.10.0/24` (`eu-central-1a`) и `10.6.11.0/24` (`eu-central-1b`), обязательные теги.*

**Security Group веб-сервера.** Новую группу для веб-сервера я не создавал. У `web-server` из ЛР3 уже есть группа `timecapsule-dev-web-sg`. Она пропускает HTTP (80) из интернета и SSH (22) только от группы `bastion-sg`.

![Группа веб-сервера](img/lab5-web-sg.png)

*Входящие правила `timecapsule-dev-web-sg`: HTTP (80) из `0.0.0.0/0` и SSH (22) от `timecapsule-dev-bastion-sg`.*

**Security Group базы.** Я создал группу `lab5-rds-sg` с одним входящим правилом: PostgreSQL (TCP 5432), источник — группа `timecapsule-dev-web-sg`. Подключиться к базе могут только экземпляры с группой `web-sg`. Сейчас это `web-server` и `app-server`.

![Группа базы](img/lab5-rds-sg.png)

*Входящее правило `lab5-rds-sg`: PostgreSQL (5432) только от группы `timecapsule-dev-web-sg`.*

### Задание 2. База RDS

Я создал базу `lab5-db` с параметрами:

- PostgreSQL 18.6 (последняя версия), шаблон `Sandbox`.
- Класс `db.t4g.micro` (2 vCPU, 1 ГиБ), хранилище `gp3` 20 ГиБ, автоматическое увеличение хранилища выключено.
- Пользователь `dbadmin`, пароль `Self managed`.
- Группа подсетей `lab5-db-subnets`, зона `eu-central-1a`, без публичного доступа, группа `lab5-rds-sg`. Опцию `Connect to an EC2 compute resource` я не использовал: она создаёт свои группы безопасности.
- База данных `lab5`.
- Резервные копии хранятся 7 дней.
- Шифрование ключом `aws/rds` и защита от удаления включены.

![Connectivity & security](img/lab5-db-connectivity.png)

*Вкладка `Connectivity & security` во время создания базы: `Internet access gateway` выключен, единственная группа `lab5-rds-sg`, подключённых через RDS ресурсов EC2 нет. Endpoint появляется после создания базы.*

![Configuration](img/lab5-db-configuration.png)

*Вкладка `Configuration`: PostgreSQL 18.6, база `lab5`, `db.t4g.micro`, шифрование `aws/rds`, `gp3` 20 ГиБ, `Storage autoscaling: Disabled`, `Multi-AZ: No`, `Deletion protection: Enabled`. ARN закрыт.*

![Maintenance & backups](img/lab5-db-backups.png)

*Вкладка `Maintenance & backups`: `Automated backups: Enabled (7 Days)`. Сразу после создания RDS начал первый автоматический снимок `rds:lab5-db-2026-11-01-20-09`.*

### Задание 3. Подключение к базе

Отдельную ВМ я не создавал. Для подключения я использовал `web-server` из ЛР3 (`timecapsule-dev-web`). У него есть группа `timecapsule-dev-web-sg` и клиент `psql` 16, который я установил в ЛР3. Я подключаюсь к нему через bastion.

![web-server](img/lab5-web-instance.png)

*`timecapsule-dev-web` в подсети `public-a`, приватный адрес `10.6.0.104`. ARN и номер аккаунта закрыты.*

**Подключение.** Я подключился командой из вкладки `Connectivity & security` (`Code snippets` → `PSQL`). Команда скачивает корневые сертификаты RDS `global-bundle.pem` и включает проверку сертификата сервера (`sslmode=verify-full`):

```bash
curl -o global-bundle.pem https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem
export RDSHOST="lab5-db.czck6sc2u684.eu-central-1.rds.amazonaws.com"
psql "host=$RDSHOST port=5432 dbname=lab5 user=dbadmin sslmode=verify-full sslrootcert=./global-bundle.pem"
```

Клиент `psql` 16.15 выдал предупреждение: версия сервера 18. Для заданий это не важно.

![psql](img/psql-conninfo.png)

*`SELECT version()`: PostgreSQL 18.6 на `aarch64` (процессор Graviton). `\conninfo`: база `lab5`, пользователь `dbadmin`, адрес `10.6.10.181`, соединение SSL (TLSv1.3).*

**Таблица.** Я создал таблицу `notes` и добавил три строки:

```sql
CREATE TABLE notes (
    id         SERIAL PRIMARY KEY,
    body       VARCHAR(100) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
INSERT INTO notes (body) VALUES ('first'), ('second'), ('third');
SELECT * FROM notes;
```

![notes](img/notes-select.png)

*Таблица `notes` с тремя строками.*

**Адрес базы.** Я разрешил имя endpoint на `web-server` и на своём компьютере командой `dig +short`.

![dig](img/endpoint-dig.png)

*На `web-server` имя endpoint разрешается в приватный адрес `10.6.10.181` (подсеть `private-a`). На моём компьютере `dig +short` вернул пустой ответ.*

Пустой ответ на моём компьютере дал DNS-сервер домашнего роутера. Для базы без публичного доступа RDS возвращает приватный адрес. Из интернета к этому адресу подключиться нельзя.

**Проверки доступа.** Я проверил порт 5432 с разных машин:

```bash
timeout 5 bash -c '</dev/tcp/<endpoint>/5432' && echo open || echo closed   # на серверах
nc -zv -G 5 <endpoint> 5432                                                 # на моём компьютере
```

![Проверки доступа](img/access-check.png)

### Задание 4. Реплика для чтения

Я создал реплику `lab5-db-replica` (`Actions` → `Create read replica`): класс `db.t4g.micro`, зона `eu-central-1b`, без публичного доступа, группа `lab5-rds-sg`, без защиты от удаления. Реплика использует ту же группу подсетей и шифруется тем же ключом, что и основная база.

![Реплика](img/replica-list.png)

*Список баз: `lab5-db` с ролью `Primary` и `lab5-db-replica` с ролью `Replica`, обе в состоянии `Available`.*

Я открыл два подключения с `web-server`: к основной базе и к реплике. Затем я выполнил команды в таком порядке:

1. На реплике: `SELECT pg_is_in_recovery();`, `SELECT * FROM notes;`, `INSERT INTO notes (body) VALUES ('from replica');`.
2. На основной базе: `SELECT pg_is_in_recovery();`, `INSERT INTO notes (body) VALUES ('fourth');`.
3. На реплике: `SELECT * FROM notes;`.

![Основная база и реплика](img/primary-replica-comparison.png)

*Слева основная база: `pg_is_in_recovery` = `f`, строка `fourth` добавлена. Справа реплика: `pg_is_in_recovery` = `t`, `INSERT` завершился ошибкой `cannot execute INSERT in a read-only transaction`. Повторный `SELECT` на реплике показывает строку `fourth`.*

**Отставание реплики.** На вкладке `Monitoring` реплики я выбрал панель `CloudWatch` и нашёл метрику `ReplicaLag`.

![ReplicaLag](img/replica-lag.png)

*Метрика `ReplicaLag` реплики `lab5-db-replica`: от 30,8 до 44,8 секунды (время на графике в UTC).*

Метрика показывает время с момента последней транзакции, которую реплика получила и применила. В учебную базу почти никто не пишет, поэтому между записями значение растёт до десятков секунд. Фактическая задержка мала: строка `fourth` появилась на реплике при следующем запросе.

### Задание 5. Восстановление после ошибки

**Ошибка.** На основной базе я запомнил время, затем удалил все строки:

```sql
SELECT now() AT TIME ZONE 'UTC';   -- 2026-11-01 21:33:39 UTC
DELETE FROM notes;
```

![DELETE](img/delete-notes.png)

*Слева основная база: время `2026-11-01 21:33:39` UTC и `DELETE 4`. Справа реплика: `SELECT * FROM notes` возвращает 0 строк.*

Реплика повторила удаление. Затем я удалил реплику.

**Время восстановления.** Я подождал, пока `Latest restorable time` станет позже времени ошибки.

![Latest restorable time](img/latest-restore-time.png)

*`Latest restorable time`: 1 ноября 2026, 23:37:47 (UTC+2), то есть 21:37:47 UTC. Это позже момента 21:33:39 UTC.*

**Восстановление.** Я выбрал `lab5-db` → `Actions` → `Restore to point in time` → `Custom date and time`. Консоль показывает время в часовом поясе UTC+2, поэтому я ввёл 23:33:39. Параметры копии: имя `lab5-db-restore`, одна зона, `db.t4g.micro`, группа подсетей `lab5-db-subnets`, без публичного доступа, без защиты от удаления. Форма предупреждает, что новая база получит группу безопасности по умолчанию, поэтому я вручную выбрал `lab5-rds-sg` и убрал `default`.

![Restore to point in time](img/restore-form.png)

*Форма `Restore to point in time`: источник `lab5-db`, время 2026/11/01 23:33:39 (UTC+2:00), имя копии `lab5-db-restore`.*

**Проверка.** Когда копия перешла в состояние `Available`, я подключился к ней с `web-server`.

![Строки после восстановления](img/restore-notes.png)

*Копия `lab5-db-restore`: в таблице `notes` четыре строки, включая `fourth`.*

Копия содержит все строки на момент 21:33:39 UTC, до `DELETE`. Затем я удалил копию без финального снимка и без сохранения автоматических резервных копий.

### Завершение Части 1

1. Я выключил защиту от удаления у `lab5-db` через `Modify` с применением сразу (`Apply immediately`).
2. Я удалил `lab5-db` без финального снимка и без сохранения автоматических резервных копий.
3. После удаления базы я удалил группу подсетей `lab5-db-subnets` и группу `lab5-rds-sg`.
4. Я проверил, что не осталось ни реплики, ни копии.

![Очистка](img/part1-cleanup.png)

*Слева список баз RDS: `Databases (0)`. Справа список групп подсетей: `Subnet groups (0)`. Номер аккаунта закрыт.*

## Часть 2. Продвинутый уровень

### Задание 6. База приложения

**Группа подсетей.** Я создал группу подсетей `timecapsule-dev-db-subnets` из подсетей `private-a` и `private-b` с обязательными тегами.

![Группа подсетей приложения](img/rds-subnets.png)

*Группа `timecapsule-dev-db-subnets`: `timecapsule-dev-private-a` (`10.6.10.0/24`, `eu-central-1a`) и `timecapsule-dev-private-b` (`10.6.11.0/24`, `eu-central-1b`). ARN закрыт.*

**Security Group.** Я создал группу `timecapsule-dev-rds-sg` с одним входящим правилом: PostgreSQL (5432) от группы `timecapsule-dev-web-sg`. Эта группа есть у `app-server`.

![Группа базы приложения](img/rds-sg.png)

*Входящее правило `timecapsule-dev-rds-sg`: PostgreSQL (5432) только от `timecapsule-dev-web-sg`. Номер аккаунта закрыт.*

**База.** Я создал базу `timecapsule-dev-rds` с параметрами учебной базы, но с другими именами и версией:

- PostgreSQL 16.15. На `db-server` работает PostgreSQL 16, а на `app-server` установлены `pg_dump` и `psql` версии 16. Одна основная версия исключает ошибку `server version mismatch`.
- Шаблон `Sandbox`, `db.t4g.micro`, `gp3` 20 ГиБ без автоматического увеличения.
- Группа подсетей `timecapsule-dev-db-subnets`, зона `eu-central-1a`, без публичного доступа, группа `timecapsule-dev-rds-sg`.
- Поле `Initial database name` пустое.
- Резервные копии 7 дней, шифрование `aws/rds`, защита от удаления.

Имя главного пользователя я оставил по умолчанию: `postgres`, а не `dbadmin`. Поэтому в задании 8 я подключаюсь под `postgres`. Пароль задан вручную (`Self managed`).

![Connectivity & security](img/rds-connectivity.png)

*Вкладка `Connectivity & security`: endpoint `timecapsule-dev-rds.czck6sc2u684.eu-central-1.rds.amazonaws.com`, порт 5432, зона `eu-central-1a`, группа подсетей `timecapsule-dev-db-subnets`, `Publicly accessible: No`. Входящее правило группы `timecapsule-dev-rds-sg` разрешает доступ только от `sg-02abac58eeac51074` (`timecapsule-dev-web-sg`).*

![Configuration](img/rds-configuration.png)

*Вкладка `Configuration`: PostgreSQL 16.15, имени базы данных нет, главный пользователь `postgres`, шифрование `aws/rds`, `gp3` 20 ГиБ, `Multi-AZ: No`, `Deletion protection: Enabled`. ARN закрыт.*

**Проверка доступа.** Я проверил порт 5432 базы с `app-server` и с bastion.

![Проверка доступа к базе приложения](img/rds-access-check.png)

*Слева `app-server` (группа `web-sg`): порт 5432 `timecapsule-dev-rds` открыт (`open`). Справа bastion (группа `bastion-sg`): `closed`. Мой адрес закрыт.*

### Задание 7. Ночная остановка базы

**Политика.** Я создал политику `timecapsule-dev-rds-stop`. Она разрешает одно действие для одной базы:

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": "rds:StopDBInstance",
    "Resource": "arn:aws:rds:eu-central-1:<ACCOUNT_ID>:db:timecapsule-dev-rds"
  }]
}
```

![Политика расписания](img/scheduler-policy.png)

*Политика `timecapsule-dev-rds-stop`: `rds:StopDBInstance` только для ARN базы. Номер аккаунта в ARN закрыт.*

**Роль.** В мастере создания роли нет готового варианта для EventBridge Scheduler, есть только EventBridge. Поэтому я выбрал `Custom trust policy` и указал сервис `scheduler.amazonaws.com`. Затем я подключил политику `timecapsule-dev-rds-stop` и назвал роль `timecapsule-dev-scheduler-role`.

![Роль расписания](img/scheduler-role-trust.png)

*Вкладка `Trust relationships` роли `timecapsule-dev-scheduler-role`: брать роль на себя может только `scheduler.amazonaws.com`. ARN закрыт.*

**Расписание.** Я создал расписание `timecapsule-dev-rds-nightly-stop`:

- `Cron-based schedule`, для проверки выражение `30 00 * * ? *` (00:30, через несколько минут после создания).
- Часовой пояс `Europe/Chisinau`, `Flexible time window: Off`.
- Цель `All APIs` → `Amazon RDS` → `StopDBInstance`, входные данные `{"DbInstanceIdentifier": "timecapsule-dev-rds"}`.
- Роль `timecapsule-dev-scheduler-role` (`Use existing role`).

![Расписание для проверки](img/schedule-test.png)

*Расписание с выражением `30 00 * * ? *` в часовом поясе `Europe/Chisinau`, следующий запуск 3 ноября 2026 в 00:30 (UTC+02:00). ARN закрыт.*

В 00:30 расписание вызвало `StopDBInstance` (событие в CloudTrail см. в задании 11). Через несколько минут база перешла в состояние `Stopped temporarily`.

![База остановлена расписанием](img/schedule-stopped.png)

*Вкладка `Logs & events`: событие `DB instance stopped` 3 ноября 2026 в 00:36. Подсказка у статуса: база запустится автоматически 10 ноября 2026 в 00:36, через 7 дней.*

Затем я заменил выражение на `0 23 * * ? *` и запустил базу.

![Расписание на 23:00](img/schedule-23.png)

*Расписание после изменения: `0 23 * * ? *`, ближайшие запуски каждый день в 23:00 (UTC+02:00).*

### Задание 8. Пользователь и база данных

На `app-server` я скачал корневые сертификаты RDS и подключился к базе данных `postgres` под главным пользователем с проверкой сертификата. Затем я создал пользователя и базу данных приложения:

```sql
CREATE USER timecapsule;
\password timecapsule
GRANT timecapsule TO postgres;
CREATE DATABASE timecapsule OWNER timecapsule;
\l
```

Пароль я взял из `DB_PASSWORD` в `.env`, поэтому `.env` менять не нужно. Команда `\password` не сохраняет пароль в истории `psql`.

![Пользователь и база данных](img/rds-create-user.png)

*Подключение по TLSv1.3 с `sslmode=verify-full`, создание пользователя `timecapsule` и базы данных `timecapsule`. В списке `\l` владелец базы данных `timecapsule` — пользователь `timecapsule`.*

### Задание 9. Перенос данных

На `app-server` я выгрузил базу с `db-server` и загрузил её в RDS. Имя `db.timecapsule.internal` в этот момент ещё указывало на `db-server`. Флаг `ON_ERROR_STOP=1` останавливает загрузку на первой ошибке.

```bash
pg_dump -h db.timecapsule.internal -U timecapsule -d timecapsule --no-owner --no-privileges -f timecapsule.sql
psql -h timecapsule-dev-rds.czck6sc2u684.eu-central-1.rds.amazonaws.com -U timecapsule -d timecapsule -v ON_ERROR_STOP=1 -f timecapsule.sql
```

![Выгрузка и загрузка](img/pg-dump-load.png)

*Загрузка в RDS без ошибок: три таблицы, три последовательности, `COPY 4`, `COPY 8` и `COPY 3` (строки таблиц `capsules`, `notifications` и `users`), индексы и внешние ключи.*

Я сравнил количество строк в обеих базах:

```bash
psql -h <host> -U timecapsule -d timecapsule -c "SELECT (SELECT count(*) FROM users) AS users, (SELECT count(*) FROM capsules) AS capsules;"
```

![Количество строк](img/row-counts.png)

*В `db-server` (`db.timecapsule.internal`) и в RDS одинаковое количество строк: 3 пользователя и 4 капсулы.*

Выгрузка содержит хеши паролей пользователей, поэтому я удалил её.

![Удаление выгрузки](img/rm-dump.png)

*После `rm timecapsule.sql` файла выгрузки в домашней папке `app-server` нет.*

### Задание 10. Переключение приложения

**DNS.** В приватной зоне `timecapsule.internal` я удалил запись A `db` и сразу создал запись CNAME `db` на endpoint базы с TTL 60 секунд.

![Запись CNAME](img/route53-cname.png)

*Запись `db.timecapsule.internal`: тип `CNAME`, значение `timecapsule-dev-rds.czck6sc2u684.eu-central-1.rds.amazonaws.com`, TTL 60.*

![dig](img/dig-cname.png)

*`dig db.timecapsule.internal` на `app-server`: DNS-сервер VPC `10.6.0.2` возвращает CNAME на endpoint, а endpoint разрешается в `10.6.10.239` с TTL 5 секунд.*

**Шифрование.** Приложение написано на PHP. Строка подключения в `src/db.php` не задаёт `sslmode`, поэтому библиотека `libpq` использует значение по умолчанию `prefer` и сама включает TLS. RDS for PostgreSQL 16 по умолчанию принимает только зашифрованные соединения (`rds.force_ssl=1`). Менять `.env` не понадобилось.

**Проверка.** Я открыл `/health`, создал капсулу с картинкой и нашёл её в RDS.

![health](img/health-rds.png)

*`/health` после переключения: `status` и `db` — `ok`.*

![Новая капсула в RDS](img/capsule-rds.png)

*Справа капсула «First Capsule on RDS!» с вложением. Слева запрос через `db.timecapsule.internal`, то есть уже к RDS: капсула с `id` 6 создана 2026-11-02 23:05:19 UTC.*

**Удаление db-server.** Я остановил `db-server` и открыл `/health`, приложение продолжило работать. Затем я удалил сервер (`Terminate`).

![Серверы без db-server](img/instances-no-db.png)

*`timecapsule-dev-db` в состоянии `Terminated`, `timecapsule-dev-web` остановлен, работают только bastion и `app-server`. Справа `/health` отвечает `ok`. Номер аккаунта закрыт.*

### Задание 11. Обслуживание базы

**Перезагрузка.** На своём компьютере я запустил цикл, который каждые 2 секунды открывает `/health`, и перезагрузил базу (`Actions` → `Reboot`):

```bash
while true; do printf '%s ' "$(date +%T)"; curl -s -m 5 -w ' HTTP %{http_code}\n' http://3.71.138.68/health; sleep 2; done
```

![health во время перезагрузки](img/health-reboot.png)

*С 01:15:03 до 01:15:09 `/health` возвращает HTTP 500 с `"db":"error"` и подсказкой `Cannot connect to the database`. С 01:15:12 снова HTTP 200.*

**События.** На вкладке `Logs & events` видны все действия с базой.

![События базы](img/rds-events.png)

*События 3 ноября 2026: две перезагрузки (`DB instance shutdown` и `DB instance restarted` в 01:13–01:14 и в 01:15) и остановка (`DB instance stopped` в 01:24). Цикл на скриншоте выше записал вторую перезагрузку.*

**Остановка.** Я остановил базу (`Actions` → `Stop temporarily`) и открыл приложение.

![Приложение без базы](img/app-db-stopped.png)

*Главная страница возвращает ошибку 500: `Cannot connect to the database`.*

Шаг 4 (запуск и повторная проверка) я не повторял: в конце работы база должна быть остановлена. Запуск после остановки я уже проверил в задании 7. После запуска endpoint не изменился, и в заданиях 8–10 я подключался к нему без изменений.

**CloudTrail.** В `Event history` я выбрал события `StopDBInstance`.

![StopDBInstance в CloudTrail](img/cloudtrail-stop.png)

*Два вызова `StopDBInstance` для `timecapsule-dev-rds`. В 00:30:12 базу остановило расписание: имя пользователя `98bf726c46213fa…` — это имя сессии роли `timecapsule-dev-scheduler-role`. В 01:19:49 базу остановил я (`cloudstudent`). Номер аккаунта в ARN ключа KMS закрыт.*

### Задание 12. Архитектура и решение

Я обновил схему из ЛР4 по образцу рисунка 5.1. `db-server` и временный NAT Gateway удалены. База `timecapsule-dev-rds` находится в `private-a` внутри группы подсетей `timecapsule-dev-db-subnets`. Пунктиром показаны реплика из Части 1 и связь роли с расписанием.

![Архитектура](img/architecture.png)

*Схема после ЛР5. Исходный файл: `docs/architecture-lab5.drawio`.*

Пользователи обращаются к `app-server` по HTTP через Internet Gateway. `app-server` находит базу по имени `db.timecapsule.internal`: запись CNAME в приватной зоне Route 53 указывает на endpoint RDS. Подключение идёт по порту 5432 с TLS, группа `timecapsule-dev-rds-sg` пропускает его только от `web-sg`. Вложения хранятся в S3, как в ЛР4. EventBridge Scheduler каждый вечер в 23:00 вызывает `StopDBInstance` от имени роли `timecapsule-dev-scheduler-role`.

Решение о размещении базы записано в [ADR-0004](../adr/0004-database-hosting.md).

### Завершение работы

Учебных ресурсов с префиксом `lab5-` не осталось (см. «Завершение Части 1»). Базу приложения я остановил. Остальные ресурсы Части 2 остаются для следующих работ.

![База остановлена](img/rds-final-stopped.png)

*`timecapsule-dev-rds` в состоянии `Stopped temporarily`.*

## Ответы на контрольные вопросы

### Вопросы из заданий

1. **Почему для ограничения доступа удобнее использовать Security Group источника, а не его IP-адрес?**

   Правило с источником-группой пропускает каждый экземпляр, к которому подключена эта группа, независимо от его адреса. Если сервер пересоздать с другим адресом или добавить второй сервер, правило не нужно менять. Правило с IP-адресом перестанет работать после замены сервера. Диапазон адресов подсети открыл бы базу и для других серверов в этой подсети.

2. **Зачем указывать две подсети, если учебная база будет работать в одной зоне?**

   RDS требует, чтобы группа подсетей покрывала минимум две зоны доступности. Тогда RDS может создать в другой зоне реплику, резервный экземпляр Multi-AZ или восстановленную копию без изменения группы. В задании 4 реплика попала в подсеть `private-b` в зоне `eu-central-1b` через ту же группу `lab5-db-subnets`.

3. **Как убедиться, что база принимает подключения только с нужного сервера?**

   Нужно попробовать подключиться к порту 5432 с разных машин. С `web-server`, у которого есть группа `web-sg`, порт открыт. С сервера без этой группы (bastion) и с моего компьютера подключение не устанавливается до истечения времени ожидания. Кроме этого, на вкладке `Connectivity & security` видно, что у базы нет публичного доступа, и видна группа `lab5-rds-sg` с единственным правилом.

4. **Почему для базы выбрана зона `eu-central-1a`?**

   `web-server` и `app-server` находятся в подсети `public-a` в зоне `eu-central-1a`. Если база в той же зоне, запросы не выходят за пределы зоны: задержка меньше, и AWS не берёт плату за трафик между зонами.

5. **От чего защищает `deletion protection`, а от чего нет?**

   Защита от удаления не даёт удалить экземпляр базы через консоль или API, пока её не выключат через `Modify`. Она не защищает от удаления данных внутри базы командами `DELETE` или `DROP`, от неверных изменений настроек и от остановки базы. Пользователь с правом `ModifyDBInstance` может выключить защиту и затем удалить базу. От потери данных защищают резервные копии.

6. **Почему `INSERT` на реплике не выполнился?**

   Реплика работает в режиме восстановления (`pg_is_in_recovery()` = `t`). Она только применяет журнал изменений (WAL), который получает от основной базы. Поэтому PostgreSQL разрешает на реплике только чтение и отклоняет любую запись ошибкой `cannot execute INSERT in a read-only transaction`.

7. **Чем реплика для чтения отличается от резервного экземпляра Multi-AZ?**

   Реплика для чтения получает изменения асинхронно, имеет свой endpoint и обрабатывает запросы чтения. При отказе основной базы реплика не заменяет её сама: её нужно повысить вручную (`Promote`), и у неё будет другой endpoint. Резервный экземпляр Multi-AZ получает изменения синхронно и не принимает запросы. При отказе основной базы RDS автоматически переключается на него за 1–2 минуты, endpoint остаётся прежним. Реплика нужна для распределения нагрузки чтения, Multi-AZ нужен для отказоустойчивости.

8. **Почему реплика не спасла данные?**

   Реплика повторяет все изменения основной базы, в том числе ошибочные. Через несколько секунд после `DELETE` на реплике тоже не осталось строк. Репликация защищает от отказа сервера или зоны, но не защищает от ошибок пользователя. От таких ошибок защищают резервные копии и восстановление на момент времени.

9. **Почему восстановление создаёт новую базу, а не откатывает старую?**

   RDS восстанавливает базу из ежедневного снимка и применяет к нему журнал изменений до выбранного момента. Результат — новый экземпляр с новым endpoint. Старая база продолжает работать и сохраняет изменения, которые сделали после ошибки. Можно сравнить данные, перенести нужные строки или переключить приложение на копию. Если время выбрано неверно, восстановление можно повторить.

10. **Какие параметры базы приложения вы выбрали бы иначе для рабочей системы с реальными пользователями? Почему?**

    Я включил бы Multi-AZ, чтобы база автоматически переключалась на резервный экземпляр при отказе зоны. Я выбрал бы класс с постоянной производительностью и большим объёмом памяти: у `db.t4g.micro` 1 ГиБ памяти и ограниченный запас процессорного времени. Я включил бы автоматическое увеличение хранилища с верхним пределом и хранил бы резервные копии дольше 7 дней. Пароль главного пользователя я хранил бы в Secrets Manager с ротацией и настроил бы оповещения CloudWatch. Ночную остановку для рабочей системы я бы не использовал: пользователи работают и ночью.

11. **Зачем расписанию своя роль, если вы и сами можете остановить базу?**

    Расписание работает без меня: в 23:00 я могу быть не в консоли. Сервис EventBridge Scheduler не может использовать учётные данные моего пользователя IAM. Он берёт на себя роль и получает временные учётные данные. Политика доверия роли разрешает это только сервису `scheduler.amazonaws.com`.

12. **Почему роль может остановить только одну базу?**

    Это принцип минимальных привилегий. Политика роли разрешает только `rds:StopDBInstance` и только для ARN `timecapsule-dev-rds`. Если в расписании указать другую базу или другое действие, AWS отклонит вызов. Роль не может запустить, изменить или удалить базу, даже если её учётные данные попадут к другому человеку.

13. **Почему приложению нужен отдельный пользователь, а не `dbadmin`?**

    Главный пользователь (`dbadmin`, у меня `postgres`) входит в роль `rds_superuser`. Он может создавать пользователей и базы данных и читать все базы экземпляра. Пользователь `timecapsule` владеет только базой данных `timecapsule`. Если пароль из `.env` попадёт к злоумышленнику, он получит доступ только к данным приложения. Пароль главного пользователя не хранится на сервере, и его можно менять независимо от приложения.

14. **Почему не пришлось менять `DB_HOST`?**

    В `DB_HOST` записано имя `db.timecapsule.internal`, а не адрес сервера. Я изменил только запись в приватной зоне Route 53: вместо записи A на `db-server` теперь запись CNAME на endpoint RDS. TTL записи 60 секунд, поэтому приложение получило новый адрес без изменений в `.env` и без перезапуска.

15. **Какие обязанности из ЛР3 перешли к AWS, а какие остались за вами?**

    К AWS перешли установка обновлений ОС и PostgreSQL в окно обслуживания, автоматические резервные копии и восстановление на момент времени, замена сломанного оборудования, шифрование хранилища и сертификаты TLS. NAT Gateway для обновлений больше не нужен. За мной остались сетевой доступ (подсети и Security Group), пользователи и пароли, схема и данные, выбор параметров базы, переход на новую основную версию и контроль расходов (остановка и расписание).

16. **Что показывал `/health` во время перезагрузки?**

    Около 8 секунд `/health` возвращал HTTP 500 с `"db":"error"` и подсказкой `Cannot connect to the database`. Затем ответ сразу стал `ok`. Приложение не нужно перезапускать: PHP открывает новое соединение с базой при каждом запросе.

17. **Изменился ли endpoint после остановки и запуска?**

    Нет. Имя endpoint `timecapsule-dev-rds.czck6sc2u684.eu-central-1.rds.amazonaws.com` одинаковое на вкладке `Connectivity & security` до остановки в задании 7 и в командах заданий 9–10 после запуска. IP-адрес за этим именем может измениться, потому что после запуска экземпляр может работать на другом сервере. Поэтому приложение обращается к базе по имени, а запись A для endpoint имеет TTL 5 секунд.

18. **Какую ошибку получает расписание, если база уже остановлена?**

    Эту ситуацию я не воспроизводил. Остановить можно только базу в состоянии `Available`, поэтому RDS отвечает ошибкой `InvalidDBInstanceState`. База остаётся остановленной, то есть результат для нас тот же. История запусков у расписания не хранится: неудачный вызов виден в CloudTrail как событие `StopDBInstance` с кодом ошибки.

### Вопросы раздела «Контрольные вопросы»

1. **Как проходит запрос от браузера до базы? Какие проверки проходит соединение на каждом шаге?**

   Браузер отправляет запрос на Elastic IP `3.71.138.68`, порт 80. Internet Gateway передаёт его на приватный адрес `app-server` `10.6.0.81`. Network ACL пропускает трафик, группа `web-sg` пропускает порт 80. nginx передаёт запрос в PHP-FPM, приложение проверяет сессию и права пользователя. PHP получает адрес `db.timecapsule.internal` от DNS-сервера VPC: CNAME на endpoint, затем приватный адрес `10.6.10.239`. Пакет идёт по локальному маршруту VPC. Группа `timecapsule-dev-rds-sg` пропускает порт 5432 только от `web-sg`. RDS требует TLS и проверяет пароль пользователя `timecapsule`, а PostgreSQL проверяет права на базу данных `timecapsule`.

2. **Чем репликация отличается от резервного копирования?**

   Репликация непрерывно копирует текущее состояние базы на другой экземпляр. Она повторяет все изменения, в том числе ошибочные, и защищает от отказа сервера или зоны. Резервное копирование сохраняет состояние базы на моменты времени в отдельное хранилище. Оно позволяет вернуться в прошлое после ошибки пользователя, но восстановление занимает время и создаёт новый экземпляр. Задание 5 показало разницу: после `DELETE` реплика тоже опустела, а восстановление вернуло строки.

3. **Как пережить отказ зоны `eu-central-1a` и сколько это будет стоить?**

   Сейчас база и `app-server` находятся в `eu-central-1a`, поэтому отказ зоны остановит приложение. Дешёвый вариант: восстановить базу на последний момент в `private-b`, запустить `app-server` из образа в `public-b` и изменить запись CNAME. Это ничего не стоит до аварии, но займёт десятки минут, а потеря данных составит до 5 минут. Автоматический вариант: RDS Multi-AZ, второй `app-server` в `eu-central-1b` и балансировщик нагрузки. Multi-AZ примерно удваивает стоимость экземпляра и хранилища, а балансировщик стоит около $20 в месяц.

4. **Как вы решили проблему автоматического запуска базы через 7 дней?**

   Расписание `timecapsule-dev-rds-nightly-stop` каждый день в 23:00 (`Europe/Chisinau`) вызывает `StopDBInstance`. Если AWS запустит базу через 7 дней, расписание остановит её в тот же вечер. Поэтому база работает без присмотра не больше суток. Проверка в задании 7 показала, что расписание действительно останавливает базу. Если база уже остановлена, вызов завершается ошибкой, и ничего не меняется.

## Вывод

В ходе работы я создал учебную базу Amazon RDS for PostgreSQL в приватных подсетях VPC из ЛР3. Доступ к базе ограничен тремя способами: у базы нет публичного доступа, она находится в подсетях без маршрута в интернет, а группа `lab5-rds-sg` пропускает порт 5432 только от группы `web-sg`. Соединение с базой зашифровано TLS, а клиент проверяет сертификат сервера.

Реплика для чтения получила изменения основной базы и отклонила запись. Работа показала, что реплика не защищает от ошибок пользователя: после `DELETE` строки исчезли и на реплике. Восстановление на момент времени вернуло все четыре строки в новый экземпляр `lab5-db-restore`. После работы я удалил базу, группу подсетей и группу `lab5-rds-sg`.

Во второй части я перенёс базу TimeCapsule с `db-server` в RDS `timecapsule-dev-rds` через `pg_dump` и `psql`. Количество строк в обеих базах совпало. Приложение переключилось на новую базу после замены одной записи DNS: `DB_HOST` и `.env` не изменились. Приложение работает в RDS под отдельным пользователем `timecapsule` по TLS. `db-server` удалён, обновления и резервные копии базы теперь выполняет AWS. Перезагрузка базы прервала работу приложения примерно на 8 секунд. Расписание EventBridge Scheduler от имени роли с одним разрешением каждый вечер останавливает базу и ограничивает расходы, даже если AWS запустит её через 7 дней.

## Список использованных источников

1. Лекция «Облачные базы данных. Amazon RDS».
2. Amazon RDS User Guide: Working with a DB instance in a VPC. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_VPC.WorkingWithRDSInstanceinaVPC.html
3. Amazon RDS User Guide: Controlling access with security groups. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/Overview.RDSSecurityGroups.html
4. Amazon RDS User Guide: Creating an Amazon RDS DB instance. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_CreateDBInstance.html
5. Amazon RDS User Guide: Using SSL/TLS to encrypt a connection to a DB instance. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.SSL.html
6. Amazon RDS User Guide: Working with DB instance read replicas. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_ReadRepl.html
7. Amazon RDS User Guide: Restoring a DB instance to a specified time. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_PIT.html
8. Amazon RDS User Guide: Deleting a DB instance. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_DeleteInstance.html
9. Amazon RDS User Guide: Multi-AZ DB instance deployments. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/Concepts.MultiAZSingleStandby.html
10. PostgreSQL Documentation: System Administration Functions (`pg_is_in_recovery`). — URL: https://www.postgresql.org/docs/current/functions-admin.html
11. Amazon RDS User Guide: Introduction to backups. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_WorkingWithAutomatedBackups.html
12. Amazon RDS User Guide: Stopping an Amazon RDS DB instance temporarily. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_StopInstance.html
13. Amazon RDS API Reference: StopDBInstance. — URL: https://docs.aws.amazon.com/AmazonRDS/latest/APIReference/API_StopDBInstance.html
14. Amazon EventBridge Scheduler User Guide: What is Amazon EventBridge Scheduler? — URL: https://docs.aws.amazon.com/scheduler/latest/UserGuide/what-is-scheduler.html
15. Amazon EventBridge Scheduler User Guide: Using universal targets. — URL: https://docs.aws.amazon.com/scheduler/latest/UserGuide/managing-targets-universal.html
16. Amazon EventBridge Scheduler User Guide: Setting up (execution role). — URL: https://docs.aws.amazon.com/scheduler/latest/UserGuide/setting-up.html
17. PostgreSQL Documentation: pg_dump. — URL: https://www.postgresql.org/docs/16/app-pgdump.html
18. Amazon Aurora User Guide: What is Amazon Aurora? — URL: https://docs.aws.amazon.com/AmazonRDS/latest/AuroraUserGuide/CHAP_AuroraOverview.html
19. Amazon RDS for PostgreSQL Pricing. — URL: https://aws.amazon.com/rds/postgresql/pricing/
