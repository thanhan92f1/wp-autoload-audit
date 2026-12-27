# Security Policy

## Supported versions

Only the latest released minor version receives security fixes.

## Reporting a vulnerability

Please do **not** open a public issue for security problems.

Report it privately through GitHub's
[private vulnerability reporting](https://github.com/thanhan92f1/wp-autoload-audit/security/advisories/new)
("Security" tab -> "Report a vulnerability"). You should get a first answer within
7 days. Once a fix is available a security advisory will be published and you will
be credited unless you prefer otherwise.

This tool runs with the privileges of whoever runs WP-CLI and writes to the
`wp_options` table, so issues such as SQL injection, unsafe file handling in
`snapshot`/`restore`, or changes applied despite `--dry-run` are in scope.
