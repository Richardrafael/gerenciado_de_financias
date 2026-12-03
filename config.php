<?php
/**
 * Configurações locais da aplicação (100% offline/XAMPP).
 * Compatível com PHP 7.4+.
 */

$nodeDefault = 'node';
$winNode = 'C:\\Program Files\\nodejs\\node.exe';
if (file_exists($winNode)) {
    $nodeDefault = $winNode;
}

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'gerenciador_financas',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'node_bin' => $nodeDefault,
    'upload_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'uploads',
];
