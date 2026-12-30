# Authentication security hardening V1

This additive migration adds a per-user session revocation version and a shared MySQL/MariaDB rate-limit bucket table. It does not change roles, existing users, password hashes, orders, or sessions in the database.

Apply `V1_auth_security_hardening.sql` once to each application database before deploying code that uses the new fields/table. Check the target database first; do not replay it where its column and table already exist.

`AUTH_RATE_LIMIT_KEY` is mandatory in production and must contain at least 32 cryptographically random bytes, shared by all PHP workers. It HMACs account and IP identifiers before persistence. If it is absent or too short in production, login throttling and password-reset issuance fail closed; the application logs a fixed diagnostic without the secret. Development may use SHA-256 pseudonyms when the key is absent, but this fallback is not suitable for production because a database reader could guess low-entropy e-mail addresses. Store the key in the local `.env` or the production secret manager, never in Git.

Rate-limit rows expire and are opportunistically cleaned in bounded batches during authentication traffic; no scheduler is required.

Password-reset links are random, stored only as SHA-256 hashes, single-use, and valid for 15 minutes. Reset requests also have a persistent 60-second minimum interval per account, in addition to the account and IP quotas. Public responses remain generic whether or not an account exists.
