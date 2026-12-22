# Deployment

Every pull request runs the lint, unit and integration tests and the build.
A push to `main` then continues:

1. **Staging:** migrate the staging database, copy the files, check the site responds.
2. **Approval:** the run waits. The client looks at staging; a reviewer clicks
   *Review deployments > Approve* on the run page in GitHub.
3. **Production:** the same package goes through the same steps.

Until `PRODUCTION_ENABLED` is `true`, pushes to `main` also deploy to
InfinityFree over FTP (`deploy.yml`), once the tests and build pass. There is no
approval step, and migrations are not run there: run new ones by hand in
phpMyAdmin before merging. That job turns itself off when Hostinger production
is switched on.

## One-time setup

### On Hostinger, for staging and again for production

1. Create the (sub)domain with SSL, and a **separate database** for each.
   The plan must include SSH access.
2. In the web root, create `config.php` and `db.php` from
   `deploy/config.example.php` and `deploy/db.example.php`, and `.env` from
   `.env.example` with the real passwords. Also upload `env.php`, which
   `config.php` needs before the first deployment. Then open `https://your-site/.env`:
   it must show an error. If it shows the file, delete `.env` from the server
   straight away and change the passwords.
   For Google login, set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` in `.env`,
   and add `<APP_URL>/google_auth.php` to the client's authorized redirect URIs.
   Deployments never touch these files.
3. Production only: import the live database, and copy `uploads/` and `gallery/`
   from the current host.
4. Add the public half of a new SSH key, made only for deployments:
   `ssh-keygen -t ed25519 -f rewind_deploy -N ""`

If the staging folder sits inside the production web root, that is fine: a
release only removes files an earlier release put there.

### On GitHub

In **Settings > Environments**, create `staging` and `production`. On
`production`, tick **Required reviewers** and add who may approve. The pipeline
refuses to deploy to production without that rule. Reviewers need access to the
repository, so a client without a GitHub account tells you, and you approve.

Add to each environment:

| Name | Kind | Example |
| --- | --- | --- |
| `SSH_PRIVATE_KEY` | secret | contents of `rewind_deploy` |
| `SSH_HOST` | variable | server IP from hPanel > SSH Access |
| `SSH_PORT` | variable | `65002` on shared hosting, usually `22` on a VPS |
| `SSH_USER` | variable | `u123456789` |
| `SSH_KNOWN_HOSTS` | variable | output of `ssh-keyscan -p PORT HOST` |
| `DEPLOY_PATH` | variable | `/home/u123456789/domains/example.com/public_html` |
| `SITE_URL` | variable | `https://staging.example.com`, no trailing slash |

Then switch the stages on under **Settings > Secrets and variables > Actions >
Variables** (repository variables): `STAGING_ENABLED` = `true`, and later
`PRODUCTION_ENABLED` = `true`.

## Database changes

Add `migrations/YYYY_MM_DD_what_it_does.sql`. It runs once per database, before
the new files are copied, so the old code must still work with it: add columns
first, and drop them in a later release.

MySQL cannot undo a half-finished `ALTER`, so take a database backup in hPanel
before approving a release that contains a migration.

The first run on an existing database compares it with `schema.sql`. If columns
are missing it changes nothing and prints the statements to run.

## Rolling back

Revert the commit on `main` and let it go through the pipeline. Migrations are
not reversed. Old packages stay in `~/rewind-releases` on the server; delete them
now and then.

## Running the tests locally

`php tests/unit.php`, and `tests/integration.sh` with the `DB_*` variables
pointing at an empty database whose name ends in `_test`.
