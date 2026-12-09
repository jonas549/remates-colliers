<?php

namespace App\Pruebas;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Respaldo completo de la base en un .sql (comprimido con gzip si está zlib) escrito con PDO, sin mysqldump: el
 * hosting de producción deshabilita proc_open, popen y exec (09/12).
 *
 * Se restaura con phpMyAdmin (Importar) o con `mysql base < archivo.sql` (descomprimido antes si es .gz).
 * Incluye la estructura (SHOW CREATE TABLE) y los datos en INSERT de a 200 filas.
 */
class RespaldoBase
{
    private const FILAS_POR_INSERT = 200;

    /** @return list<string> Nombres de las tablas de la base, ordenados. */
    public static function tablas(): array
    {
        // Desde Laravel 12 getTables() sin esquema trae TODAS las bases visibles: en MySQL se limita a la de la app.
        $conexion = DB::connection();
        $esquema = in_array($conexion->getDriverName(), ['mysql', 'mariadb'], true) ? $conexion->getDatabaseName() : null;
        $tablas = array_map(fn (array $t) => (string) $t['name'], Schema::getTables($esquema));
        sort($tablas);

        return array_values(array_filter($tablas, fn (string $t) => ! str_starts_with($t, 'sqlite_')));
    }

    /** @return array<string, int> Filas de cada tabla. */
    public static function conteos(): array
    {
        $conteos = [];
        foreach (self::tablas() as $tabla) {
            $conteos[$tabla] = DB::table($tabla)->count();
        }

        return $conteos;
    }

    /** @return array{ruta: string, bytes: int, tablas: int, filas: int} */
    public function exportar(string $carpeta): array
    {
        File::ensureDirectoryExists($carpeta, 0750);
        $gzip = function_exists('gzopen');
        $ruta = rtrim($carpeta, '/\\') . DIRECTORY_SEPARATOR . 'respaldo-'
            . CarbonImmutable::now('UTC')->format('Ymd-His') . '-' . bin2hex(random_bytes(3)) . ($gzip ? '.sql.gz' : '.sql');

        $archivo = $gzip ? gzopen($ruta, 'wb6') : fopen($ruta, 'wb');
        if ($archivo === false) {
            throw new RuntimeException("No se pudo escribir el respaldo en {$ruta}.");
        }
        $escribir = fn (string $texto) => $gzip ? gzwrite($archivo, $texto) : fwrite($archivo, $texto);

        $conexion = DB::connection();
        $pdo = $conexion->getPdo();
        $mysql = in_array($conexion->getDriverName(), ['mysql', 'mariadb'], true);
        $tablas = self::tablas();
        $filas = 0;

        $escribir('-- Respaldo de ' . $conexion->getDatabaseName() . ' · ' . CarbonImmutable::now('UTC')->format('Y-m-d H:i:s') . " UTC\n");
        $escribir("-- Generado por colliers:prueba-produccion (PHP/PDO, sin mysqldump)\n\n");
        if ($mysql) {
            $escribir("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        }

        foreach ($tablas as $tabla) {
            $q = $mysql ? "`{$tabla}`" : "\"{$tabla}\"";
            $escribir("-- Tabla {$tabla}\nDROP TABLE IF EXISTS {$q};\n");
            if ($mysql) {
                $crear = (array) DB::selectOne("SHOW CREATE TABLE {$q}");
                $escribir((string) ($crear['Create Table'] ?? array_values($crear)[1]) . ";\n");
            } else {
                $escribir((string) DB::table('sqlite_master')->where('type', 'table')->where('name', $tabla)->value('sql') . ";\n");
            }

            $lote = [];
            $columnas = null;
            foreach (DB::table($tabla)->cursor() as $fila) {
                $fila = (array) $fila;
                $columnas ??= implode(', ', array_map(fn ($c) => $mysql ? "`{$c}`" : "\"{$c}\"", array_keys($fila)));
                $lote[] = '(' . implode(', ', array_map(fn ($v) => match (true) {
                    $v === null => 'NULL',
                    is_bool($v) => $v ? '1' : '0',
                    is_int($v), is_float($v) => (string) $v,
                    default => $pdo->quote((string) $v),
                }, $fila)) . ')';
                $filas++;
                if (count($lote) >= self::FILAS_POR_INSERT) {
                    $escribir("INSERT INTO {$q} ({$columnas}) VALUES\n" . implode(",\n", $lote) . ";\n");
                    $lote = [];
                }
            }
            if ($lote !== []) {
                $escribir("INSERT INTO {$q} ({$columnas}) VALUES\n" . implode(",\n", $lote) . ";\n");
            }
            $escribir("\n");
        }
        if ($mysql) {
            $escribir("SET FOREIGN_KEY_CHECKS=1;\n");
        }
        $gzip ? gzclose($archivo) : fclose($archivo);
        @chmod($ruta, 0640);

        return ['ruta' => $ruta, 'bytes' => (int) filesize($ruta), 'tablas' => count($tablas), 'filas' => $filas];
    }
}
