<?php
declare(strict_types=1);

namespace Dawri;

use PDO;
use PDOException;

final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = Config::get('DB_HOST', '127.0.0.1');
        $port = Config::get('DB_PORT', '3306');
        $name = Config::get('DB_NAME', 'dawri');
        $user = Config::get('DB_USER', 'dawri_app');
        $password = Config::get('DB_PASSWORD', '');

        try {
            self::$connection = new PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]
            );
            self::$connection->exec("SET time_zone = '+00:00'");
            return self::$connection;
        } catch (PDOException $exception) {
            error_log('Dawri database connection failed: ' . $exception->getMessage());
            throw new HttpException(503, 'قاعدة البيانات غير متاحة. تحقق من تشغيل MySQL وإعداد الاتصال.');
        }
    }
}
