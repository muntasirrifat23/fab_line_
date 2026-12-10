<?php

if (!function_exists('ensureThreeDecimalQuantity')) {
    function ensureThreeDecimalQuantity(mysqli $db, string $tableName): void
    {
        if (!in_array($tableName, ['knitting_program', 'knit_card'], true)) {
            throw new InvalidArgumentException('Unsupported quantity table.');
        }

        $result = $db->query("SHOW COLUMNS FROM `{$tableName}` LIKE 'QTY'");
        if (!$result) {
            throw new RuntimeException('Unable to inspect ' . $tableName . '.QTY: ' . $db->error);
        }

        $column = $result->fetch_assoc();
        $result->free();
        if (!$column) {
            throw new RuntimeException('Required column ' . $tableName . '.QTY was not found.');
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

        $sql = "ALTER TABLE `{$tableName}` MODIFY COLUMN QTY DECIMAL({$precision},3){$unsigned}{$nullClause}{$defaultClause}";
        if (!$db->query($sql)) {
            throw new RuntimeException('Unable to set ' . $tableName . '.QTY precision to 3 decimals: ' . $db->error);
        }
    }
}
