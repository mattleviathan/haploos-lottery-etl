# CLAUDE.md

Console-only Laravel 13 app (no web routes, no `public/`, no frontend). See
README.md for the ingest flow and how to add a parser.

- Run PHP on the host; MySQL is the `compose.yaml` container on port 3320.
  Tests use the `lottery_etl_testing` database and need `gpg` installed.
- `vendor/bin/pint` before committing.
- Inbound files can contain cardholder data. Never log row contents or put
  them in exception messages, and never write decrypted data to disk.
- The lottery web app lives in `../lottery` and will read this database
  through a read-only user.
