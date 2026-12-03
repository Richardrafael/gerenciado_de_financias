<?php

class PdfExtractor
{
    /**
     * Executa o script Node.js (pdfjs-dist) para extrair linhas reconstruídas do PDF.
     *
     * @param string $pdfPath
     * @param string $password
     * @return array
     */
    public static function extract($pdfPath, $password = '')
    {
        $cfg = Database::getConfig();
        $nodeBin = isset($cfg['node_bin']) ? $cfg['node_bin'] : 'node';
        $scriptPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'extract_pdf.mjs';

        if (!file_exists($scriptPath)) {
            return [
                'ok' => false,
                'error_code' => 'SCRIPT_NOT_FOUND',
                'message' => 'Script de extração não encontrado em scripts/extract_pdf.mjs.',
            ];
        }

        if (!file_exists($pdfPath)) {
            return [
                'ok' => false,
                'error_code' => 'FILE_NOT_FOUND',
                'message' => 'Arquivo PDF não encontrado.',
            ];
        }

        $cmd = [$nodeBin, $scriptPath, $pdfPath];

        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        foreach (['SystemRoot', 'SYSTEMROOT', 'PATH', 'Path', 'TEMP', 'TMP', 'USERPROFILE'] as $key) {
            if (!isset($env[$key]) && isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
                $env[$key] = $_SERVER[$key];
            }
        }
        if ($password !== '') {
            $env['PDF_PASSWORD'] = $password;
        } else {
            unset($env['PDF_PASSWORD']);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($cmd, $descriptors, $pipes, dirname(__DIR__), $env);
        if (!is_resource($process)) {
            return [
                'ok' => false,
                'error_code' => 'NODE_EXEC_FAILED',
                'message' => 'Não foi possível executar o Node.js para ler o PDF. Verifique se o Node está instalado.',
            ];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $decoded = json_decode(trim((string) $stdout), true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_OUTPUT',
                'message' => 'Retorno inválido do extrator de PDF (exit ' . $exitCode . '). ' . trim((string) $stderr),
                'raw_stdout' => $stdout,
                'raw_stderr' => $stderr,
            ];
        }

        return $decoded;
    }
}
