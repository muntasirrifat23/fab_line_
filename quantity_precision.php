<?php

if (!function_exists('formatCompactQuantity')) {
    function formatCompactQuantity(mixed $value): string
    {
        if (!is_numeric($value)) {
            $value = 0;
        }

        $formatted = number_format((float)$value, 3, '.', '');
        $formatted = rtrim(rtrim($formatted, '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }
}

if (!function_exists('ensureThreeDecimalQuantity')) {
    function ensureThreeDecimalQuantity(mysqli $db, string $tableName, string $columnName = 'QTY'): void
    {
        $allowedColumns = [
            'knitting_program' => ['QTY'],
            'knit_card' => ['QTY'],
            'knitting_production' => ['PQTY'],
            'knitting_inspection' => ['OQTY', 'RQTY', 'UQTY', 'QTY'],
            'knitting_store' => ['QTY'],
            'knitting_store_zone' => ['QTY'],
        ];
        if (!isset($allowedColumns[$tableName]) || !in_array($columnName, $allowedColumns[$tableName], true)) {
            throw new InvalidArgumentException('Unsupported quantity table.');
        }

        $result = $db->query("SHOW COLUMNS FROM `{$tableName}` LIKE '{$columnName}'");
        if (!$result) {
            throw new RuntimeException('Unable to inspect ' . $tableName . '.' . $columnName . ': ' . $db->error);
        }

        $column = $result->fetch_assoc();
        $result->free();
        if (!$column) {
            throw new RuntimeException('Required column ' . $tableName . '.' . $columnName . ' was not found.');
        }

        $type = strtolower((string)($column['Type'] ?? ''));
        if (preg_match('/^(?:decimal|numeric)\((\d+),(\d+)\)/', $type, $matches)) {
            $precision = (int)$matches[1];
            $scale = (int)$matches[2];
            if ($scale >= 3) {
                return;
            }
            $precision = min(65, max(12, ($precision - $scale) + 3));
        } else {
            $precision = 18;
        }

        $unsigned = preg_match('/\bunsigned\b/', $type) ? ' UNSIGNED' : '';
        $nullable = strtoupper((string)($column['Null'] ?? 'NO')) === 'YES';
        $nullClause = $nullable ? ' NULL' : ' NOT NULL';
        $defaultClause = '';
        if (array_key_exists('Default', $column)) {
            if ($column['Default'] === null) {
                if ($nullable) {
                    $defaultClause = ' DEFAULT NULL';
                }
            } elseif (is_numeric($column['Default'])) {
                $defaultClause = ' DEFAULT ' . $column['Default'];
            } else {
                $defaultClause = " DEFAULT '" . $db->real_escape_string((string)$column['Default']) . "'";
            }
        }

        $sql = "ALTER TABLE `{$tableName}` MODIFY COLUMN `{$columnName}` DECIMAL({$precision},3){$unsigned}{$nullClause}{$defaultClause}";
        if (!$db->query($sql)) {
            throw new RuntimeException('Unable to set ' . $tableName . '.' . $columnName . ' precision to 3 decimals: ' . $db->error);
        }
    }
}

if (!function_exists('ensureStringValueColumn')) {
    function ensureStringValueColumn(mysqli $db, string $tableName, string $columnName): void
    {
        $allowedColumns = [
            'knitting_production' => ['SL_VDQ'],
        ];
        if (!isset($allowedColumns[$tableName]) || !in_array($columnName, $allowedColumns[$tableName], true)) {
            throw new InvalidArgumentException('Unsupported string-value column.');
        }

        $result = $db->query("SHOW COLUMNS FROM `{$tableName}`");
        if (!$result) {
            throw new RuntimeException('Unable to inspect ' . $tableName . '.' . $columnName . ': ' . $db->error);
        }

        $column = null;
        while ($candidate = $result->fetch_assoc()) {
            if (($candidate['Field'] ?? '') === $columnName) {
                $column = $candidate;
                break;
            }
        }
        $result->free();
        if (!$column) {
            throw new RuntimeException('Required column ' . $tableName . '.' . $columnName . ' was not found.');
        }

        $type = strtolower((string)($column['Type'] ?? ''));
        $isTextType = preg_match('/^(?:tinytext|text|mediumtext|longtext)$/', $type) === 1;
        $isWideCharacterType = preg_match('/^(?:var)?char\((\d+)\)/', $type, $matches) === 1
            && (int)$matches[1] >= 500;
        if ($isTextType || $isWideCharacterType) {
            return;
        }

        $nullable = strtoupper((string)($column['Null'] ?? 'NO')) === 'YES';
        $nullClause = $nullable ? ' NULL' : ' NOT NULL';
        $defaultClause = '';
        if (array_key_exists('Default', $column)) {
            if ($column['Default'] === null) {
                if ($nullable) {
                    $defaultClause = ' DEFAULT NULL';
                }
            } else {
                $defaultClause = " DEFAULT '" . $db->real_escape_string((string)$column['Default']) . "'";
            }
        }

        $sql = "ALTER TABLE `{$tableName}` MODIFY COLUMN `{$columnName}` VARCHAR(500){$nullClause}{$defaultClause}";
        if (!$db->query($sql)) {
            throw new RuntimeException('Unable to preserve full values in ' . $tableName . '.' . $columnName . ': ' . $db->error);
        }
    }
}
