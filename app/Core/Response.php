<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . View::url($path), true, 303);
        exit;
    }

    public static function back(string $fallback = '/admin'): never
    {
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        $host = parse_url($ref, PHP_URL_HOST);
        if ($ref !== '' && $host === ($_SERVER['HTTP_HOST'] ?? null)) {
            header('Location: ' . $ref, true, 303);
            exit;
        }
        self::redirect($fallback);
    }

    public static function abort(int $status, string $message = ''): never
    {
        http_response_code($status);
        if (Request::wantsJson()) {
            self::json(['error' => $message ?: 'Erreur ' . $status], $status);
        }
        View::render('error', ['status' => $status, 'message' => $message ?: 'Erreur ' . $status], 'layouts/bare');
        exit;
    }

    public static function csv(string $filename, array $header, iterable $rows): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\w.-]/', '_', $filename) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM pour Excel
        fputcsv($out, $header, ';');
        foreach ($rows as $row) {
            // Neutralise les formules (injection CSV).
            $row = array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row);
            fputcsv($out, $row, ';');
        }
        fclose($out);
        exit;
    }
}
