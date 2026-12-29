---
name: migrate-to-bref-php
description: Migrate a Laravel or Symfony application deployed on AWS Lambda with Bref from serverless.yml to bref.php, keeping its CloudFront distribution, domain, S3 files, DynamoDB tables and network. Use when a project has a serverless.yml and the user wants bref.php.
---

# Migrate from `serverless.yml` to `bref.php`

`bref.php` is experimental: its options can still change.

`bref.php` is deployed over the existing CloudFormation stack. CloudFormation keeps a resource as long as it stays in the stack under the same logical ID, and deletes what is no longer there. The work is to write `bref.php`, then to run `bref deploy --preview` until nothing important is deleted.

Expect up to 30 seconds of errors when the traffic moves (none to 27 seconds in our tests), and about 8 minutes for the deployment. When the domain is already on CloudFront, the domain, the DNS records and the distribution do not change (otherwise, see the end of step 3).

## Rules

- Never run `bref deploy` with `bref.php` before step 5. Previews deploy nothing.
- **Never run `bref deploy --force` before the user has seen the resources that the last preview deletes, and agreed to it.** CloudFormation does not bring back a deleted table.
- Start with the least important environment. Each environment is migrated separately, with the same `bref.php`: `<environment>` below is the one that is being migrated.
- Do not print or commit secrets. The definitions in a preview come from the deployed stack: they can contain values that `serverless.yml` read from SSM, a database password for example.

## Before starting

Check these, and stop to tell the user if one is not met:

1. The environment is deployed with Bref Cloud (`bref deploy`), not with `serverless deploy`: Bref Cloud must know it to preview the migration. And `bref/bref` is in version 4. From version 3, first upgrade to version 4 with `serverless.yml`, deploy, and check the application. Then migrate.
2. `vendor/bref/bref/src/Cloud/App.php` has a `reuseResources()` method, and `bref deploy --help` lists `--preview`.
3. `bref.php` can define every function of `serverless.yml`. It cannot define functions in Node or Python, REST APIs, HTTP routes (`httpApi`, `http`) on another function than the web one, layers (for PHP extensions, use `useDockerfile()`, with a `.dockerignore` instead of `patterns`), or crons outside of the framework (Laravel's scheduler, `addCron()` with Symfony). It has no `provisionedConcurrency` either: without it, the cold starts come back.

## 1. Write `bref.php`

Keep `serverless.yml` until the end. With Laravel (`Bref\Cloud\Symfony` for Symfony):

```php
<?php declare(strict_types=1);

use Bref\Cloud;
use Bref\Cloud\Laravel;

require_once __DIR__ . '/vendor/autoload.php';

Cloud::team('acme');

$app = new Laravel(
    name: 'my-app',
    php: '8.4',
    region: 'eu-west-3',
);
$app->addQueue();
```

All the options are described in the PHPDoc of `App.php`, `Laravel.php` and `Symfony.php` in `vendor/bref/bref/src/Cloud/`.

| `serverless.yml` | `bref.php` |
| --- | --- |
| `service` | `name`, **identical** |
| `provider.stage`, `--env` | `--env`, **identical**: name and environment identify what is already deployed |
| `bref.team` | `Cloud::team()` |
| `provider.region` | `region`, identical |
| PHP version in `runtime` (`php-84-fpm`) | `php: '8.4'`, **identical** |
| `provider.architecture` | `architecture`, **identical**. When `serverless.yml` does not set it: `'x86'`, because `bref.php` uses ARM by default |
| `php-XX-fpm` function | created automatically, settings in `web` |
| web function with `OctaneHandler` (`php-XX` runtime) | Laravel: `octane: true`, settings in `web`. Not `addFunction()` |
| `php-XX-console` function | created automatically, settings in `artisan` (Laravel) or `console` (Symfony) |
| `schedule` that runs `schedule:run` | Laravel: `scheduler: true` |
| other `schedule` events of the console function | Laravel: move them to the scheduler of the application **before the migration**: add them to the scheduler, remove these events from `serverless.yml` (keep the `schedule:run` one, or add it), and deploy that everywhere with `serverless.yml`. Symfony: `addCron()` |
| `queue` construct | `addQueue()`. The first one without a name if jobs do not use `onQueue()`. Keep its settings: `worker.memorySize` → `memory`, `worker.timeout` → `timeout`, `maxRetries` → `tries` (Laravel only: with Symfony, `retry_strategy.max_retries` of the transport in `messenger.yaml`, and a `failure_transport`), `maxConcurrency` → `maxInstances`, `fifo: true` → a name that ends with `.fifo`. There is no `batchSize`: jobs run one at a time |
| `storage` construct | created automatically (`Storage`). With `publicPath`: `storage(publicPath: 'public')`, **the same path** without a slash at the start or the end, and remove `AWS_URL: ${construct:storage.publicUrl}` from the variables, Bref Cloud sets it |
| `server-side-website` construct | created automatically (`Cdn`, `Public`), see "Assets" below |
| `domain`, `certificate` of the website | `domain([...])` with **every** domain: a missing one is removed from the distribution. The domains differ per environment: `if (Cloud::environment() === 'prod') { $app->domain([...]); }`. The preview does not see that a domain belongs to another environment |
| `provider.logRetentionInDays` | `logRetentionDays`, at most `3653` (10 years). Without it in `serverless.yml`, the logs are kept forever: `bref.php` keeps 90 days by default, and the first deployment deletes the older logs. Ask the user how long to keep them |
| `provider.environment` | `variables`, without those that Bref Cloud sets, and without `${...}`. `bref.php` adds others to check (all below) |
| `${ssm:...}`, `bref-ssm:...` | secrets, see below |
| `provider.iam` statements | `allow()`. Not needed for the storage bucket and the queues |
| `provider.vpc` | `vpc`, per environment too when the subnets differ |
| WebSocket API (`bref/laravel-websockets`), with its function and its DynamoDB table | `useWebsockets()`. The address of the API changes: pages that are already open reconnect after a reload |
| functions with their own handler | `addFunction()`, and what triggers them: see "Triggers of the functions" below |
| `resources`, other constructs, plugins | step 3 |
| `package.patterns` | `patterns`, only what the defaults do not exclude |

Keep the `memorySize` and the `timeout` of each function (`provider` ones included): the defaults are not the same. The `timeout` is at most 58 seconds for `web`, and 1800 for the others. Also `ephemeralStorageSize` → `tmp`, and `reservedConcurrency` of the web function → `maxInstances` in `web`. The preview does not compare the functions that are created again.

### `${...}` variables

`bref.php` does not resolve the variables of the Serverless Framework: `${sls:stage}`, `${self:...}`, `${param:...}`, `${env:...}`, `${construct:...}` or `${cf:...}` would be deployed as they are written, and the preview does not see it. Replace each one with its value or with PHP, e.g. `Cloud::environment()` for `${sls:stage}`, or `Cloud::ref()` for a resource of the stack.

Only `${ssm:/path}` works, alone in the value (not `redis://${ssm:/path}:6379`) and with a literal path. If a parameter does not exist, the preview and the deployment fail and name it.

### Variables that Bref Cloud sets

Remove these ones from the variables, and keep the others, e.g. `BREF_BINARY_RESPONSES` or `BREF_LOOP_MAX`:

- `AWS_BUCKET`, `BREF_STACK_NAME`, `BREF_RUNTIME`
- Laravel with `addQueue()`: `QUEUE_CONNECTION`, `SQS_PREFIX`, `SQS_SUFFIX`, `SQS_QUEUE`, `BREF_QUEUE_TRIES`, `BREF_QUEUE_BACKOFF`
- Laravel with `useWebsockets()`: `BROADCAST_CONNECTION`, `BREF_WEBSOCKET_API_ID`, `BREF_WEBSOCKET_STAGE`, `BREF_WEBSOCKET_STORE`, `BREF_WEBSOCKET_DYNAMODB_TABLE`
- With `useDatabase()`, except Aurora DSQL: `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` (Laravel) or `DATABASE_URL` (Symfony). If one of them is a secret at `/<name>/<environment>/`, it is refused too: `serverless.yml` still reads it, so ask the user before deleting it
- With an Aurora DSQL database (`useDsqlDatabase()` or `useDatabase()`): `DB_CONNECTION`, `DB_HOST` and `DB_USERNAME`
- Symfony with `addQueue()`: `MESSENGER_TRANSPORT_DSN` for the first queue, `MESSENGER_TRANSPORT_DSN_<QUEUE>` for the others

### The `.env` file

With `serverless.yml`, the `.env` file is usually deployed with the code, often written by the CI. **With Laravel, `bref.php` does not deploy it any more** (nor `.env.*`), and the preview does not show it: every variable that is only in this file would be missing (`APP_NAME`, `MAIL_*`, `CACHE_STORE`, API keys…). Find the `.env` that is deployed for this environment (in the CI, not the local one), and go through all its variables:

- Not a secret: in `variables`.
- A secret: ask the user to run `bref secret:create <VARIABLE> --env=<environment>`.
- Set by Bref Cloud or by `bref.php`: see "Variables that Bref Cloud sets" above and "Variables that `bref.php` adds" below.

If the user wants to keep the file for now: `patterns: ['.env']` deploys it, and the variables of the functions take precedence over it. Bref Cloud does not read this file: with `addQueue()` and without `useDatabase()`, set at least `DB_CONNECTION` and `DB_HOST` in `variables`, else the preview fails with "Without a database, the queued jobs that fail would be lost". Lambda allows 4 KB of variables per function: if the preview reports this limit, leave the variables that are not secret in the file.

With `useDockerfile()`, `patterns` has no effect: the `.env` file is in the image if the Dockerfile copies it and `.dockerignore` does not exclude it. Exclude it once its variables are moved, or leave it out of `.dockerignore` to keep the file for now.

With Laravel, also look at the environment variables of the CI job that runs `config:cache` or `optimize`: their values are deployed in `bootstrap/cache/config.php`, and nowhere else. This file is no longer deployed (step 5): move them in the same way.

With Symfony, the `.env` files are still deployed, except `.env.local` and `.env.*.local`: if the CI writes one of these, move its variables in the same way.

### Variables that `bref.php` adds

`bref.php` also sets variables that `serverless.yml` did not, and they take precedence over a deployed `.env`. The preview does not show it. Compare them with the values that the application has today, from `provider.environment`, else from the `.env` that `serverless.yml` deploys for this environment, else from `config/`. When one differs, set the current value in `variables`:

- Laravel:
  - `APP_ENV` is the name of the environment: `prod`, when it is often `production` today. `app()->isProduction()` and `environments()` in the scheduler depend on it.
  - `SESSION_DRIVER` is `cookie`: with another driver today, every user is logged out.
  - `FILESYSTEM_DISK`, `FILESYSTEM_CLOUD` and `FILESYSTEM_DRIVER` are `s3`.
  - `LOG_CHANNEL` is `stderr`, `APP_DEBUG` is `0`.
  - `APP_URL` is the URL of the first domain of `domain()`, else the one of CloudFront: links in emails and signed URLs use it. Without a domain, the web function does not get it: set it if the application reads `config('app.url')` during requests.
- With `storage(publicPath: ...)`: `AWS_URL` is the URL of the bucket. Keep the current value if it is another one, e.g. a CDN.
- Symfony: `APP_ENV` is `prod`, `APP_DEBUG` is `0`, and `SYMFONY_TRUSTED_PROXIES` and `SYMFONY_TRUSTED_HEADERS` trust CloudFront. `DEFAULT_URI` is the URL of the first domain of `domain()`, else the one of CloudFront (not in the web function without a domain).

### Triggers of the functions

`addFunction()` has `sqs`, `sns` and `eventBridge`. The preview does not tell that a function lost its trigger: check each of its `events`.

- `sqs`: the function receives one message at a time, there is no `batchSize`. A queue or a topic of the stack goes to `cloudformation.yml` (step 3), then `sqs: Cloud::getAtt('Imports', 'Arn')` or `sns: Cloud::ref('MailTopic')`.
- `s3`: without `existing: true`, the Serverless Framework created the bucket in the stack (`S3Bucket…`). Copy it to `cloudformation.yml` with its logical ID (step 3), replace its Lambda notifications with `NotificationConfiguration: { EventBridgeConfiguration: { EventBridgeEnabled: true } }`, and use `eventBridge` with a pattern on this bucket. The function receives another event format: its handler becomes an `EventBridgeHandler`.
- `schedule`: it calls a handler, while the scheduler of Laravel and `addCron()` (Symfony) run a console command. Write a command that does the same work and, like for the crons of the console function in the table above, replace the event with it **before the migration**: Laravel: add the command to the scheduler, remove the event from `serverless.yml`, deploy that everywhere. Symfony: run the command from a `schedule` event of the console function in `serverless.yml`, then `addCron()`. Remove the events that only keep a function warm.
- Others (DynamoDB stream, Kinesis…): declare the trigger in `cloudformation.yml`, on the live version of the function, e.g. `!Ref FunctionInboundMailLiveAlias` for `inbound-mail`.

### Assets

Lift only sends to the bucket the paths listed in `assets`. With `bref.php`, **every file and directory at the root of `public/`** (except PHP files and symbolic links) is served from the bucket, and its path no longer reaches the application. The preview does not show it. Compare both lists:

- A file or directory at the root of `public/` with the same path as a route of the application, e.g. `public/docs/` and `/docs/{page}`, or `public/sitemap.xml` and `/sitemap.xml`: rename or remove one of them.
- `/robots.txt` and `/favicon.ico` never reach the application, even without a file in `public/`. If a route serves them, they must become files, written when the application is built if they differ per environment (`robots.txt` that blocks search engines outside of production).
- An asset outside of `public/`, e.g. `'/css/*': resources/css`: move it to `public/`, or set `assets` in `bref.php` if they are all in another directory.
- `errorPage`, `redirectToMainDomain` and `forwardedHeaders` have no equivalent: if they are set, tell the user.

### CI

An environment is deployed either with `serverless.yml` or with `bref.php`, never with both: once it is migrated, deploying `serverless.yml` deletes what `bref.php` created, and nothing prevents it. Before migrating an environment, stop its automatic deployments of `serverless.yml`. In the CI, its job changes to `bref deploy --env=<environment> --force`, started by hand for the migration (step 5), then to the same command without `--force`.

With both files in the project, the `bref` commands use `bref.php`. **Before `bref.php` is merged**, add `--config=serverless.yml` to the commands of the environments that are not migrated yet, in the CI and on the machines of the developers: `bref deploy --env=<other environment> --config=serverless.yml`. Without it, their deployments are refused. `bref remove` needs it too. Remove the option when the environment is migrated.

### `APP_KEY` and secrets

- **Keep the same `APP_KEY`** (`APP_SECRET` with Symfony). If it is missing, Bref Cloud generates a new one: existing encrypted data can no longer be read, and users are logged out.
- The secrets stored at `/<name>/<environment>/<VARIABLE>` in SSM, **with the exact name of the variable**, are used automatically: nothing to write. Remove them from `variables`, the same name in both is an error.
- **All of them are used**, also those that `serverless.yml` does not reference (an old `DB_HOST`, a forgotten `APP_DEBUG`), and they take precedence over a deployed `.env`. The preview does not show it. List the names, compare them with `serverless.yml`, and ask the user what to do with each one that it does not reference: `aws ssm get-parameters-by-path --path /<name>/<environment>/ --recursive --query 'Parameters[].Name' --region <region>`.
- Parameters with another name or path, e.g. `STRIPE_SECRET: ${ssm:/my-app/prod/stripe-secret}`: keep the line in `variables`. If it is removed, the preview does not see that `STRIPE_SECRET` is missing.
- For the others, the user runs `bref secret:create <VARIABLE> --env=<environment>`, which asks for the value.

### Database

- Database created in Bref Cloud, except Aurora DSQL: `useDatabase()` uses the `<name>_<environment>` database on the server, with `_` instead of `-`: `my_app_prod` for `my-app` in `prod`. If the application uses another name, set the `DB_*` variables and `vpc` instead.
- Any other database: the `DB_*` variables, the password as a secret, and `vpc` if it is private.
- Aurora DSQL (Laravel only, with `bref/laravel-dsql`):
  - Database of Bref Cloud named `<name>-<environment>`, in the same AWS account and region: `useDsqlDatabase()` uses it, with its data.
  - Database of Bref Cloud with another name: `useDatabase('<its name>')`.
  - Cluster that is not in Bref Cloud: the `DB_*` variables, and `allow('dsql:DbConnectAdmin', '<ARN of the cluster>')`. If it is in the stack, keep it like the other resources (step 3).
  - Otherwise `useDsqlDatabase()` creates an empty database: never for an application that already has data. The preview says whether the database exists.
- `useDatabase()` and `useDsqlDatabase()` run the migrations on each deployment. Without it: `$app->beforeDeploy('migrate --force')` with Laravel, `$app->beforeDeploy('doctrine:migrations:migrate --no-interaction --allow-no-migration')` with Symfony.

Check the file: `BREF_CLI_ENV=<environment> php bref.php` prints JSON.

## 2. Preview

```bash
bref deploy --preview --env=<environment>           # for a human
bref deploy --preview --env=<environment> --json    # for a program
```

It takes about 10 seconds, uploads nothing and changes nothing. In the JSON:

| Key | Meaning |
| --- | --- |
| `problems` | why the deployment would fail |
| `deleted` | deleted, with their data. Also the IAM roles and policies, the SNS subscriptions, and the policies of queues, topics and buckets that `serverless.yml` defines. With `snapshot: true`, AWS keeps a final snapshot, but the database itself is deleted |
| `kept` | leave the stack, stay in AWS. **The new application does not use them any more** |
| `replaced` | deleted and created again, **empty** (`snapshot: true`: like in `deleted`). With `retained: true`, the previous one stays in AWS outside of the stack, but the application uses the new one, empty too |
| `updated` | updated in place. Some properties have their values, e.g. `RetentionInDays: 365 → 90`. **With `mayBeReplaced: true`, CloudFormation may replace it like those of `replaced`**, it only decides during the deployment |
| `created` | new resources, for information |
| `otherDeletions` | the number of small resources that are deleted, by type, which `bref.php` creates again if it needs them: permissions, API routes… |
| `otherChanges` | the same for those that are created, updated or replaced |
| `missingSecretKeys` | `APP_KEY` or `APP_SECRET` would be generated: create the secret with the current value first |
| `dsqlDatabase` | the database of `useDsqlDatabase()`. **With `exists: false`, it would be created empty** |
| `reuseResources` | to add to `bref.php` as it is |
| `reuseCandidates` | to choose, step 3 |
| `cloudFormation` | the definitions to copy, step 3 |

## 3. Keep what matters

**A resource that `bref.php` also creates**: `reuseResources()`. Copy what the preview suggests. For the S3 buckets, the preview cannot know which one is which: `Storage` is the bucket with the files of the application, `Public` the one with the assets. **Never reuse a bucket with data as `Public`**: deployments delete the files that are not assets, and CloudFront makes them public. If in doubt, look at what the bucket contains.

```php
// Keep these lines: without them, the next deployment creates new resources, e.g. an empty bucket
$app->reuseResources([
    'Cdn' => 'websiteCDN060D946D',
    'Storage' => 'storageBucketFBC61555',
    'Public' => 'websiteAssets2A73BB69',
]);
```

Do not reuse the queues of Lift: their names are not those of `bref.php`, so CloudFormation would replace them, with their messages.

The lines of `reuseResources()` stay in `bref.php`: removing one later deletes the resource, or leaves it unused. Copy the comment too, and make sure that every branch that is deployed has these lines. They apply to every environment first deployed with `serverless.yml`, and to new ones. If an environment was created with `bref.php` before these lines existed, leave it out with a condition: `if (Cloud::environment() !== 'preview') { $app->reuseResources([...]); }`.

**The policy of a bucket**, e.g. the one that makes files public: it is deleted even when its bucket stays in AWS, and the files answer 403. Copy its definition to `cloudformation.yml` like the resources below. Not the one of the bucket reused as `Public`, nor the one of the bucket reused as `Storage` with `storage(publicPath: ...)`: a bucket has a single policy, and Bref Cloud creates these ones.

**A bucket with public files**: reused as `Storage`, its files answer 403, even with their policy, unless `storage(publicPath: ...)` makes them public. It makes a single directory public, like the `publicPath` of Lift. If the whole bucket is public (`publicPath: '*'`, `'/'` or empty), or several directories, do not reuse it as `Storage`: copy the bucket and its policy to `cloudformation.yml`, and give its name to the application in another variable than `AWS_BUCKET`, which is the name of `Storage`, with `allow()` to access it.

**A resource that `bref.php` does not create** (DynamoDB table, SNS topic, VPC, Elastic IP, database…): copy its definition from the preview to `cloudformation.yml`, **with the same logical ID**, and add the file:

```php
$app->addCloudFormation('cloudformation.yml');
```

- Copy the definitions of the preview, not those of `serverless.yml`: only the first ones have the logical IDs of Lift and of the plugins, and the values that are deployed.
- Definitions have the values of one environment. With several environments, use one file per environment (`'cloudformation-' . Cloud::environment() . '.yml'`), or replace these values with `!Ref AWS::StackName`…
- Replace the secrets with a [dynamic reference](https://docs.aws.amazon.com/AWSCloudFormation/latest/UserGuide/dynamic-references.html) (`{{resolve:secretsmanager:...}}`) before committing the file.
- A definition can reference a resource that disappears (a function, the role of the functions): point it at the new one, or remove the reference. The comments at the top of the definitions list these resources, and what to do with the parameters, conditions and mappings.
- Use `Cloud::ref('Table')` and `Cloud::getAtt('Table', 'Arn')` in `variables` and `allow()`: the application needs the names and the permissions that it had in `serverless.yml`.

**Expected to be deleted**: functions, their logs, the HTTP API, the queues, the crons. Two cases to raise with the user:

- Something outside of the stack uses an address that disappears: the `execute-api.amazonaws.com` URL or the URL of a function (webhook, mobile application), the URL or ARN of a queue, the name of a function that is deleted. It stops working. Move the callers of the URL to the domain first, and update the others right after the deployment.
- The domain is on API Gateway, not on CloudFront: a new distribution is created, the certificate must be in `us-east-1` and the DNS record must change after the deployment. Plan a longer interruption. If the API is a REST API (`http` events), check the type of the domain, the preview does not show it: `aws apigateway get-domain-name --domain-name <domain> --query endpointConfiguration.types`. `EDGE` (the default of `serverless-domain-manager`) is a CloudFront distribution managed by AWS that already uses the domain: the deployment would fail. [Migrate the domain to `REGIONAL`](https://docs.aws.amazon.com/apigateway/latest/developerguide/apigateway-regional-api-custom-domain-migrate.html) first, up to the removal of the `EDGE` endpoint: add the `REGIONAL` endpoint, change the DNS record, wait for its TTL, remove `EDGE`. HTTP APIs (`httpApi` events) are always regional.

## 4. Preview again

Repeat steps 2 and 3 until `problems` and `missingSecretKeys` are empty, and `deleted`, `replaced` and `kept` only contain what is meant to go. `ServerlessDeploymentBucket` in `deleted` is normal: it only contains the code deployed by the Serverless Framework, and Bref Cloud deletes it at the end of the deployment.

Look at each type of `deleted`, not only at the databases and the buckets: an IAM role, an SNS subscription, an alarm or an SES configuration that the application still needs has to be copied to `cloudformation.yml` too.

In `updated`, look at every resource with `mayBeReplaced: true` that has data or an address: the reused bucket and distribution, a table, a database, an IP. Find why the property in `properties` changes, and set it back to its deployed value.

Then show the user the complete list of `deleted`, `replaced`, `kept` and what may be replaced, say what each one is, and ask for their agreement.

## 5. Deploy

1. **The queues must be empty**: the messages in the old queues are lost, delayed jobs and failed jobs included. Retry or note down the failed jobs, and pick a quiet moment. In the dashboard or with the AWS CLI: `aws sqs get-queue-attributes --queue-url <url> --attribute-names All`, for each queue in `deleted`. AWS only gives approximate numbers.
2. **No important cron during the deployment**: for a few minutes, the old and the new functions both run the scheduler, and a task that is due then runs twice. Pick a time when no task sends invoices or emails, or imports data.
3. Change nothing else at the same time: no database migration, no new feature. In this first deployment, the new functions receive the traffic a few minutes before the database migrations run.
4. **Deploy what the CI deploys**: `bref deploy` uploads the directory as it is. The simplest is to run this deployment from the CI, with `--force` just this once. From another machine, use a clean clone and run the build steps of the CI for this environment (`composer install --no-dev`, the assets, the caches). Check that no local `.env` is left if it is deployed.
5. **Laravel: do not deploy `bootstrap/cache/config.php`**, not even the one built by the CI. With this file, the application ignores the variables of the functions: `variables`, the secrets, the new bucket and the new queues. Remove `config:cache` and `optimize` from the build of this environment, and delete the file. Laravel's configuration is cached when the functions start. `route:cache` and `view:cache` can stay.

Then:

```bash
bref deploy --env=<environment> --force
```

`--force` is only needed for this first deployment of each environment, without it Bref Cloud refuses to replace a stack deployed with `serverless.yml`. If CloudFormation fails, it goes back to the previous state by itself: fix the error, preview again, then deploy with `--force` again. If the deployment times out, CloudFormation keeps going: run `bref deploy --env=<environment>` without `--force`, it waits for CloudFormation to finish. It is refused only if CloudFormation went back to the previous state.

## 6. Check

- The site answers on its domain, with its CSS and JavaScript.
- A file stored before the migration opens, and an existing user is still logged in or can log in.
- A job runs, the scheduler runs: `bref logs --env=<environment> --since=15m`.
- `bref deploy --preview --env=<environment>` no longer deletes anything. AWS first finishes deleting the old resources: until then, up to 15 minutes, the preview answers to try again later.

Then deploy this environment with `bref deploy` in the CI, without `--force` and without `--config=serverless.yml`.

Once every environment is migrated:

- Delete `serverless.yml`, and the `serverless-lift` and `osls` packages if nothing else uses them.
- If a bucket named `<stack>-serverlessdeploymentbucket-…` is still there, e.g. because the first deployment failed after the CloudFormation update, it is no longer used: the user can empty it and delete it in the AWS console.
