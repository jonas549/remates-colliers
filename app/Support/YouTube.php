<?php

namespace App\Support;

/** ID de un video de YouTube a partir de lo que se pega en el panel: el ID solo o la URL completa (15/12). */
class YouTube
{
    /** Palabras de 11 letras que YouTube usa en /embed/ y no son un video. */
    private const RESERVADAS = ['live_stream', 'videoseries'];

    /**
     * El ID, o null si el texto no es un ID ni la URL de un video. Acepta watch?v=, youtu.be/, /live/, /embed/ y /shorts/,
     * con o sin «https://» y con parámetros de más (si, t, list…). La URL de un canal no tiene video: null.
     */
    public static function id(?string $texto): ?string
    {
        $texto = trim((string) $texto);
        if (preg_match('/^[A-Za-z0-9_-]{6,20}$/', $texto)) {
            return $texto;
        }

        $partes = parse_url(preg_match('#^https?://#i', $texto) ? $texto : 'https://' . $texto);
        $dominio = preg_replace('/^(www|m|music)\./', '', strtolower($partes['host'] ?? ''));
        $ruta = $partes['path'] ?? '';

        if ($dominio === 'youtu.be') {
            $id = explode('/', ltrim($ruta, '/'))[0];
        } elseif (! in_array($dominio, ['youtube.com', 'youtube-nocookie.com'], true)) {
            return null;
        } elseif (rtrim($ruta, '/') === '/watch') {
            parse_str($partes['query'] ?? '', $parametros);
            $id = $parametros['v'] ?? '';
        } elseif (preg_match('#^/(?:live|embed|shorts)/([^/]+)#', $ruta, $m)) {
            $id = $m[1];
        } else {
            return null;
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) && ! in_array($id, self::RESERVADAS, true) ? $id : null;
    }
}
