<?php
declare(strict_types=1);
header_remove('X-Powered-By');
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
echo 'ok';
