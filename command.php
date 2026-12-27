<?php

/**
 * Registers the `wp autoload-audit` command with WP-CLI.
 *
 * This file is loaded by Composer's "files" autoloader (for `wp package install`
 * and Composer installs) or directly with `wp --require=command.php`.
 */

if (!class_exists('WP_CLI')) {
    return;
}

if (!class_exists(\AutoloadAudit\Command::class)) {
    $autoloadAuditAutoloader = __DIR__ . '/vendor/autoload.php';
    if (is_readable($autoloadAuditAutoloader)) {
        require_once $autoloadAuditAutoloader;
    }
    unset($autoloadAuditAutoloader);
}

WP_CLI::add_command('autoload-audit', \AutoloadAudit\Command::class);
