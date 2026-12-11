<?php
declare(strict_types=1);

function dentalHttps(): void {
    if (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTPS'] ?? '') === '1') {
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        header('Location: https://dental.perminov.digital/', true, 308);
    } else {
        http_response_code(403);
    }
    exit;
}
