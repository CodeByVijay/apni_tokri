<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Location: ' . url_base() . '/my-marketing-preferences', true, 302);
exit;