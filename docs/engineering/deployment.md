# Deployment

The online version runs on [Laravel Cloud](https://cloud.laravel.com) (decisions.md, D50). It is one Cloud application built from this repository, with a `staging` environment that deploys the `staging` branch and a `production` environment that deploys `main`.

The video and the booth do not depend on any of this. Both run from a laptop with `composer setup` and `composer dev`.

Cloud runs the web server, TLS, autoscaling, the Cloudflare edge (DDoS protection and firewall), the database and file storage. There is no server, Nginx, Kubernetes or Redis for the team to manage.

## One Application, Not Two

When you create the application, Cloud scans the repository's top-level folders and offers the root and `tools` as separate applications. It offers `tools` because `tools/coa/requirements.txt` makes the folder look like a Python app.

Choose the **repository root**. Create one application only, and delete a `tools` application if one was created.

- The parser in `tools/coa` is a command that the Laravel queue job runs on one uploaded PDF (D42). It is not a website.
- A second application would need its own Python web framework and a public endpoint with a shared secret. Private networking between applications exists only on Private Cloud.
- It would also need the PDF passed between the two through storage, and a second deploy kept in step with the `parser_version` that `FinanceParserStream` checks. It doubles the compute bill.
- With the root selected, `tools/coa` ships inside the Laravel application, and the build commands below install its Python.

## Create the Application

1. Connect the GitHub repository and create the application from the repository root.
2. Region: **Asia Pacific (Singapore)**, `ap-southeast-1`. The database and bucket must be in the same region.
3. Environments: `production` on branch `main`, and `staging` on branch `staging`. Turn on automatic deploys for both.
4. Runtime, under each environment's **Settings > General**: **PHP 8.3** and **Node 22**, the versions CI uses (`ci.yml`). Cloud's defaults are newer.

## Database

Click **Add database** on the environment's canvas and create a new cluster:

| Setting | Value |
| :- | :- |
| Type | **Laravel Serverless Postgres 17** |
| Cluster name | `cagayan-production` or `cagayan-staging` |
| Database name | `cagayan_business` |
| Preset | **Prod** for production (7 days of recovery history). **Dev** for staging (sleeps after 5 minutes). |

- **Postgres 17, not 18 or 19.** It matches local Docker and CI (`docker/db/Dockerfile`: `postgis/postgis:17-3.5` plus pgvector). Cloud defaults new clusters to 19.
- **Not MySQL.** Business locations and barangay boundaries use PostGIS (`ST_MakePoint`, `ST_Covers`, `ST_X`, `ST_Y`).
- **PostGIS is not a dialog option.** Cloud's Postgres runs on Neon, which lists PostGIS 3.5.7 for Postgres 17. It is turned on with `CREATE EXTENSION postgis`, which the app's first migration runs.
- **pgvector is preinstalled** on every Cloud Postgres database ([Cloud Postgres docs](https://laravel.com/cloud/docs/resources/databases/postgres)). Nothing uses it. Ask Kita searches with Upstash Vector instead ([plan](../plan/active/26-12-06-ask-kita.md), D52); local Docker and CI still carry the extension.
- **One cluster per environment,** so staging can sleep and never touches production data. `cagayan_business_test` is for Pest only; it stays on laptops and in CI.
- **Use the pooler.** After attaching, set `DB_HOST` to the `-pooler` host: add `-pooler` to the first part of the host name Cloud injected.
- **Sleeping.** Any open connection keeps a cluster awake, including the queue worker. Staging sleeps only when its application sleeps.

## Prove PostGIS and pgvector First

Do this on staging before anything else.

1. Set the deploy command to `php artisan migrate --force` and deploy.
2. In the environment's **Commands** tab, run:

   ```
   php artisan tinker --execute 'echo DB::scalar("select postgis_full_version()");'
   php artisan tinker --execute 'echo DB::table("pg_available_extensions")->where("name", "vector")->value("default_version");'
   ```

3. The first answer starts with `POSTGIS="3.5`. The second prints a pgvector version such as `0.8.0`; an empty answer means pgvector is missing. If either fails, or the migration fails on `CREATE EXTENSION`, stop and contact Cloud support before going further.

## COA Report PDFs

The Executive Summary PDFs (about 350 files, 75 MB) are committed in `data/towns/executive-summaries/` and ship inside every deploy. `PublicExecutiveSummaries` reads them from the code folder, so the source links and downloads work with no bucket. Add a report to that folder through a pull request, like any other data change.

Reports a Capitol user uploads are different: they are written at run time, so they belong in the bucket.

## Storage, Queue and Scheduler

- **Object Storage.** Click **Add bucket**, choose Laravel Object Storage, **Private** visibility and location hint **Asia-Pacific**. Use one bucket per environment, with the disk name `private`. Do not make it the default disk.
  - Cloud resets the filesystem on every deploy, and each replica has its own disk, so uploaded reports and registry documents must live in the bucket.
  - The app needs `league/flysystem-aws-s3-v3` and the private-disk change before it uses the bucket (see "What Waits for Code Changes").
- **Queue worker.** On the App cluster, add a background process of type **Queue worker** with 1 process.
  - Cloud runs `php artisan queue:work` and restarts it after each deploy.
  - The upload job sets its own attempts and time limit (`config/cagayan.php`, `finances.uploads`).
  - Keep `QUEUE_CONNECTION=database`. Cloud's managed queues need the `aws/aws-sdk-php` package and stop Flex jobs at 90 seconds. They are an upgrade for later, if uploads must run while the application sleeps.
- **Scheduler.** Leave the toggle off. The app schedules nothing.

## Build and Deploy Commands

Build commands, under **Settings > General > Build configuration**:

```
composer install --no-dev
npm ci --audit false
npm run build
php artisan optimize
curl -LsSf https://astral.sh/uv/install.sh | env UV_INSTALL_DIR="$PWD/.uv" UV_NO_MODIFY_PATH=1 sh
UV_PYTHON_INSTALL_DIR="$PWD/tools/coa/.python" ./.uv/uv venv --python 3.13 tools/coa/.venv
./.uv/uv pip install --python tools/coa/.venv/bin/python -r tools/coa/requirements.txt
```

- **Python.** Cloud's PHP image has only a minimal Python with no pip, and its servers are ARM.
  - `uv` installs Python 3.13 and the parser's pinned packages into `tools/coa`, where the app looks for them by default (`COA_PYTHON` is not needed).
  - The build and the running application share one path, the same reason `php artisan optimize` can be baked in.
- **Checking it.** After the first deploy, run `tools/coa/.venv/bin/python -c "import pdfplumber, pypdfium2"` in the Commands tab. No output means the parser is ready.
- **Deploy commands.** Once "Prove PostGIS and pgvector First" passes, use:

  ```
  php artisan migrate --force
  php artisan db:seed --class=MunicipalitySeeder --force
  php artisan db:seed --class=BarangaySeeder --force
  php artisan db:seed --class=BusinessCategorySeeder --force
  php artisan db:seed --class=BusinessTypeSeeder --force
  php artisan towns:import
  php artisan barangays:import
  php artisan finances:import
  php artisan metrics:refresh
  php artisan ask:index --optional
  ```

  `ask:index` sends only changed knowledge entries to Upstash and skips quietly when Upstash is not set. Run `php artisan ask:index --fresh` once from the Commands tab after a change to how entries are written, to wipe the namespace and send every entry again.

  Every line is safe to rerun: the seeders update rows by key and the importers leave uploaded figures and sign-offs alone. They write only to the database. Cloud keeps no file a deploy command writes.

## Environment Variables

Cloud injects the database settings. Add these under **Settings > General > Environment variables**, then redeploy.

| Name | Value |
| :- | :- |
| `APP_ENV` | `production` on production, `staging` on staging |
| `APP_DEBUG` | `false` (privacy-rules.md, P14) |
| `APP_URL` | The environment's address, for example `https://...` |
| `CAGAYAN_SIMULATED` | `false`. Set `true` only for a presentation that needs the simulated records (D37). |
| `CAGAYAN_ADMIN_LOGIN_PATH` | A long random value: `php -r "echo bin2hex(random_bytes(12));"`. Production refuses to boot with the example value (D20). Share it with administrators directly, never in the repository. |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_ENCRYPT` | `true` |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | `database`, as locally. No Valkey cache is needed at this size. |
| `GROQ_API_KEY` | Ask Kita's Groq key (D52). Without it Ask Kita answers with the verified figures and knowledge text only, and voice falls back to the browser. |
| `UPSTASH_VECTOR_REST_URL`, `UPSTASH_VECTOR_REST_TOKEN` | Ask Kita's Upstash Vector index. Without them Ask Kita matches knowledge words itself. |
| `ASK_NAMESPACE` | The Upstash namespace for this environment; defaults to `APP_ENV`, so staging and production never share entries. |
| `ASK_ENABLED` | `true` to show Ask Kita, `false` to switch it off. |

Leave every `DEMO_*` value unset. Quick sign in is local only and answers 404 elsewhere (D33).

## First Data Load

The deploy commands above load the data on every deploy, so the first deploy after the PostGIS proof fills the database.

- Never run plain `db:seed`, `DemoAccountSeeder` or `WishSeeder` on Cloud. They create demo accounts and sample wishes.
- Then create the first account and give it the Super Admin role with `php artisan workspace:role <email> super_admin`.

## Domain

Add the custom domain to the production environment under **Domains**. Cloud issues the TLS certificate. Turn on HSTS once the domain works over HTTPS.

## How the Site Gets Updated

- **Code.** Merge a pull request into `staging` and Cloud deploys staging. Release `staging` into `main` (`docs/team/workflow.md`, "Releases") and Cloud deploys production. CI (`ci.yml`) runs on every pull request first.
- **A new COA report.** A Capitol user uploads the PDF on Capitol Finances. The queue worker reads it with the parser, and its figures wait as Pending until signed off or corroborated (D35, D45). No laptop or deploy is involved.
- **A parser change.** Run `composer data:finances:extract` on a laptop, check every changed value against its PDF page, and commit the CSVs. After the merge, the deploy's `finances:import` loads them. It leaves uploaded figures and signed-off evidence alone.

## Roll Back

Revert the bad commit on `staging` or `main` with a pull request. Cloud deploys the revert like any other change.

Migrations do not roll back on their own. If the bad release added a migration the previous code cannot use, run `php artisan migrate:rollback --step=1` in the Commands tab first. Read the migration's `down()` before you do: it may drop data. Point-in-time recovery restores the database into a new cluster (**Resources > Databases > Backups**).

## What Waits for Code Changes

- **Uploads and registry documents.** Until the private-disk change lands, these files sit on the instance disk and disappear at the next deploy. Figures already read stay in the database. The change moves them to the `private` bucket and adds `league/flysystem-aws-s3-v3`.
- **The metrics refresh time.** `metrics:refresh` records it on the local disk. It moves to the same disk.
- **The old workflow.** `.github/workflows/deploy.yml`, the SSH deploy from before Cloud, is retired and is deleted with that change. Leave its `DEPLOY_ENABLED` variable unset.

## Costs

- **Starter ($5 a month)** is enough for a demo: one Postgres cluster up to 1 compute unit and Flex compute.
- **Growth ($20 a month)** is for launch: autoscaling, edge rate limiting and Postgres up to 4 compute units.
- **Database.** A Dev preset cluster costs up to about $8 a month plus backup storage. A sleeping cluster bills only storage.
