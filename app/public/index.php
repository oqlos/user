<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_USER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-user-app/lib')
    ? dirname(__DIR__) . '/oqlos-user-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/UserConfig.php';
require_once $libDir . '/UserCatalog.php';
require_once $libDir . '/UserAuth.php';
require_once $libDir . '/UserRenderer.php';

use Oqlos\User\UserAuth;
use Oqlos\User\UserCatalog;
use Oqlos\User\UserConfig;
use Oqlos\User\UserRenderer;

$cfg = UserConfig::load();
$actor = UserAuth::actor();
$csrf = UserAuth::csrfToken();
$packages = UserCatalog::packages($cfg);
$plan = isset($_GET['plan']) && is_string($_GET['plan']) ? trim($_GET['plan']) : '';
$order = isset($_GET['order']) && is_string($_GET['order']) ? trim($_GET['order']) : '';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; form-action 'self' https://personauth.com https://pay.oqlos.com; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
echo UserRenderer::render($cfg, $packages, $actor, $csrf, $plan, $order);
