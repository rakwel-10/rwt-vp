<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

if (is_post()) {
    csrf_check();
    sign_out();
}
redirect('login.php');
