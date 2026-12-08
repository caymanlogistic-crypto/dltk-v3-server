<?php
declare(strict_types=1);

final class DiagnosticsPdo extends PDO {
    public function __construct(string $dsn, string $username, string $password, array $options) {
        $start = hrtime(true);
        try {
            parent::__construct($dsn, $username, $password, $options);
            $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DiagnosticsStatement::class]);
        } finally {
            DiagnosticsRequest::$active?->add('db_connect', $start);
        }
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        $start = hrtime(true);
        try {
            return parent::prepare($query, $options);
        } finally {
            DiagnosticsRequest::$active?->add('db_prepare', $start, $query);
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $start = hrtime(true);
        try {
            return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        } finally {
            DiagnosticsRequest::$active?->add('db_statement', $start, $query);
        }
    }

    public function exec(string $statement): int|false {
        $start = hrtime(true);
        try {
            return parent::exec($statement);
        } finally {
            DiagnosticsRequest::$active?->add('db_statement', $start, $statement);
        }
    }

    public function beginTransaction(): bool {
        $start = hrtime(true);
        try {
            return parent::beginTransaction();
        } finally {
            DiagnosticsRequest::$active?->add('db_begin', $start);
        }
    }

    public function commit(): bool {
        $start = hrtime(true);
        try {
            $committed = parent::commit();
            if ($committed) DiagnosticsRequest::$active?->writerReleased();
            return $committed;
        } finally {
            DiagnosticsRequest::$active?->add('db_commit', $start);
        }
    }

    public function rollBack(): bool {
        $start = hrtime(true);
        try {
            $rolledBack = parent::rollBack();
            if ($rolledBack) DiagnosticsRequest::$active?->writerReleased();
            return $rolledBack;
        } finally {
            DiagnosticsRequest::$active?->add('db_rollback', $start);
        }
    }
}

final class DiagnosticsStatement extends PDOStatement {
    public function execute(?array $params = null): bool {
        $start = hrtime(true);
        try {
            return parent::execute($params);
        } finally {
            DiagnosticsRequest::$active?->add('db_statement', $start, $this->queryString);
        }
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        $start = hrtime(true);
        try {
            return parent::fetchAll($mode, ...$args);
        } finally {
            DiagnosticsRequest::$active?->add('db_fetch', $start, $this->queryString);
        }
    }
}
