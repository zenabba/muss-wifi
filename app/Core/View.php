<?php
declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function render(string $template, array $data = [], ?string $layout = null): void
    {
        $content = self::capture($template, $data);
        if ($layout !== null) {
            $content = self::capture($layout, $data + ['content' => $content]);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        echo $content;
    }

    public static function capture(string $template, array $data = []): string
    {
        $file = BASE_PATH . '/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vue introuvable : $template");
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }

    /** Préfixe d'URL quand l'application est servie dans un sous-dossier (ex. XAMPP : /muss-wifi/public). */
    public static function base(): string
    {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
        if (!str_ends_with($script, '/index.php')) {
            return '';
        }
        return rtrim(str_replace('\\', '/', dirname($script)), '/');
    }

    public static function url(string $path): string
    {
        if (preg_match('#^https?://#', $path)) {
            return $path;
        }
        return self::base() . '/' . ltrim($path, '/');
    }

    public static function asset(string $path): string
    {
        $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
        $v = is_file($file) ? substr((string) filemtime($file), -6) : '1';
        return self::url('assets/' . ltrim($path, '/')) . '?v=' . $v;
    }
}
