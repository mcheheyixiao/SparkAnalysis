<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;
use Throwable;

final class Database
{
    private static ?self $instance = null;
    private PDO $pdo;
    private int $transactionDepth = 0;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function getInstance(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $config = self::resolveConfigFromEnv();
        self::$instance = self::fromConfig($config);
        return self::$instance;
    }

    public static function setInstance(?self $database): void
    {
        self::$instance = $database;
    }

    /**
     * @param array{dsn?: string, host?: string, port?: int, name?: string, user?: string, pass?: string, charset?: string} $config
     */
    public static function fromConfig(array $config): self
    {
        $dsn = $config['dsn'] ?? sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            (int) ($config['port'] ?? 3306),
            $config['name'] ?? 'spark_ai_analyzer',
            $config['charset'] ?? 'utf8mb4'
        );

        $pdo = new PDO(
            $dsn,
            $config['user'] ?? null,
            $config['pass'] ?? null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );

        return new self($pdo);
    }

    /**
     * @return array{host: string, port: int, name: string, user: string, pass: string, charset: string}
     */
    public static function resolveConfigFromEnv(): array
    {
        $url = Env::get('DATABASE_URL');
        if ($url !== null && $url !== '') {
            $parsed = parse_url($url);
            if ($parsed === false || !isset($parsed['host'], $parsed['path'])) {
                throw new RuntimeException('DATABASE_URL 格式无效');
            }

            return [
                'host' => $parsed['host'],
                'port' => isset($parsed['port']) ? (int) $parsed['port'] : 3306,
                'name' => ltrim($parsed['path'], '/'),
                'user' => isset($parsed['user']) ? rawurldecode($parsed['user']) : '',
                'pass' => isset($parsed['pass']) ? rawurldecode($parsed['pass']) : '',
                'charset' => Env::get('DB_CHARSET', 'utf8mb4') ?? 'utf8mb4',
            ];
        }

        return [
            'host' => Env::getFirst(['DB_HOST'], '127.0.0.1') ?? '127.0.0.1',
            'port' => Env::getInt('DB_PORT', 3306),
            'name' => Env::getFirst(['DB_NAME', 'DB_DATABASE'], 'spark_ai_analyzer') ?? 'spark_ai_analyzer',
            'user' => Env::getFirst(['DB_USER', 'DB_USERNAME'], 'root') ?? 'root',
            'pass' => Env::getFirst(['DB_PASS', 'DB_PASSWORD'], '') ?? '',
            'charset' => Env::get('DB_CHARSET', 'utf8mb4') ?? 'utf8mb4',
        ];
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->prepareAndExecute($sql, $params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->prepareAndExecute($sql, $params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function fetchColumn(string $sql, array $params = [], int $column = 0): mixed
    {
        $stmt = $this->prepareAndExecute($sql, $params);
        return $stmt->fetchColumn($column);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->prepareAndExecute($sql, $params);
        return $stmt->rowCount();
    }

    /**
     * 按原生参数类型显式绑定，避免 ATTR_EMULATE_PREPARES=false 下 LIMIT/GET_LOCK 参数类型报错。
     *
     * @param array<int|string, mixed> $params
     */
    private function prepareAndExecute(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $isList = array_is_list($params);
        foreach ($params as $key => $value) {
            $paramKey = $isList
                ? ((int) $key + 1)
                : (is_int($key) ? $key : (str_starts_with($key, ':') ? $key : ':' . $key));
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($paramKey, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $isRoot = $this->transactionDepth === 0;
        if ($isRoot) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT sp_' . $this->transactionDepth);
        }
        $this->transactionDepth++;

        try {
            $result = $callback($this);
            $this->transactionDepth--;
            if ($isRoot) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT sp_' . $this->transactionDepth);
            }
            return $result;
        } catch (Throwable $e) {
            $this->transactionDepth--;
            if ($isRoot) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT sp_' . $this->transactionDepth);
            }
            throw $e;
        }
    }

    public function acquireLock(string $name, int $timeoutSeconds = 5): bool
    {
        $val = $this->fetchColumn('SELECT GET_LOCK(?, ?)', [$name, max(0, $timeoutSeconds)]);
        return (int) $val === 1;
    }

    public function releaseLock(string $name): bool
    {
        $val = $this->fetchColumn('SELECT RELEASE_LOCK(?)', [$name]);
        return (int) $val === 1;
    }

    public function ping(): bool
    {
        $val = $this->fetchColumn('SELECT 1');
        return (int) $val === 1;
    }
}
