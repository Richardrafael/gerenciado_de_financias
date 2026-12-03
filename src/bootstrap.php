<?php
/**
 * Bootstrap compartilhado entre todas as páginas e endpoints.
 * Compatível com PHP 7.4+.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PdfExtractor.php';
require_once __DIR__ . '/Parsers/ParserUtils.php';
require_once __DIR__ . '/Parsers/NubankParser.php';
require_once __DIR__ . '/Parsers/InterParser.php';
require_once __DIR__ . '/Parsers/SantanderParser.php';
require_once __DIR__ . '/Parsers/GenericParser.php';
require_once __DIR__ . '/Parsers/CsvOfxParser.php';
require_once __DIR__ . '/Parsers/StatementParser.php';
require_once __DIR__ . '/FinanceService.php';
require_once __DIR__ . '/XlsxExporter.php';
