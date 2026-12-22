<?php

function dyeingProcessFieldNames()
{
    return [
        'SILICON', 'NONSILICON', 'NWASH', 'EWASH', 'ENZYME', 'NONENZYME',
        'PEACH', 'BRUSH', 'AOP', 'SOFTENER', 'NONSOFTENER', 'OTHERS',
        'SHEARING', 'SINGEING', 'HEAT_SET'
    ];
}

function dyeingBatchCardProcessFieldNames()
{
    return dyeingProcessFieldNames();
}

function ensureDyeingBatchCreatorColumns($db)
{
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    $result = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$result) {
        throw new RuntimeException('Could not inspect dyeing_batch_card creator columns: ' . $db->error);
    }

    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[strtoupper($column['Field'])] = $column;
    }
    $result->free();

    if (!isset($columns['CREATED_DATE'])) {
        if (!$db->query(
            'ALTER TABLE `dyeing_batch_card` ADD COLUMN `CREATED_DATE` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `HEAT_SET`'
        )) {
            throw new RuntimeException('Could not add dyeing_batch_card CREATED_DATE: ' . $db->error);
        }
    }

    if (!isset($columns['DID']) && !$db->query(
        'ALTER TABLE `dyeing_batch_card` ADD COLUMN `DID` VARCHAR(100) DEFAULT NULL AFTER `CREATED_DATE`'
    )) {
        throw new RuntimeException('Could not add dyeing_batch_card DID: ' . $db->error);
    }
    if (!isset($columns['DNAME']) && !$db->query(
        'ALTER TABLE `dyeing_batch_card` ADD COLUMN `DNAME` VARCHAR(100) DEFAULT NULL AFTER `DID`'
    )) {
        throw new RuntimeException('Could not add dyeing_batch_card DNAME: ' . $db->error);
    }

    if (!isset($columns['BATCH_CATEGORY'])) {
        if (!$db->query(
            'ALTER TABLE `dyeing_batch_card` ADD COLUMN `BATCH_CATEGORY` VARCHAR(100) NULL DEFAULT NULL AFTER `CREATED_DATE`'
        )) {
            throw new RuntimeException('Could not add dyeing_batch_card BATCH_CATEGORY: ' . $db->error);
        }
    } elseif (!$db->query(
        'ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `BATCH_CATEGORY` VARCHAR(100) NULL DEFAULT NULL AFTER `CREATED_DATE`'
    )) {
        throw new RuntimeException('Could not position dyeing_batch_card BATCH_CATEGORY before DID: ' . $db->error);
    }

    if (isset($columns['UNAME'])) {
        if (!$db->query(
            "UPDATE `dyeing_batch_card` AS `batch`
             LEFT JOIN `users` AS `user` ON TRIM(`user`.`USER_ID`) = TRIM(`batch`.`UNAME`)
             LEFT JOIN `dyeing_operator` AS `operator`
                 ON TRIM(`operator`.`DY_OP_ID`) = TRIM(`batch`.`UNAME`)
             SET `batch`.`DID` = COALESCE(NULLIF(`batch`.`DID`, ''), `user`.`USER_ID`, `operator`.`DY_OP_ID`, `batch`.`UNAME`),
                 `batch`.`DNAME` = COALESCE(NULLIF(`batch`.`DNAME`, ''), `user`.`USER_NAME`, `operator`.`DY_OP_NAME`, `user`.`USER_ID`, `operator`.`DY_OP_ID`)
             WHERE `batch`.`DID` IS NULL OR `batch`.`DID` = ''
                OR `batch`.`DNAME` IS NULL OR `batch`.`DNAME` = ''"
        )) {
            throw new RuntimeException('Could not migrate dyeing batch creator details: ' . $db->error);
        }
        if (!$db->query('ALTER TABLE `dyeing_batch_card` DROP COLUMN `UNAME`')) {
            throw new RuntimeException('Could not remove legacy dyeing_batch_card UNAME: ' . $db->error);
        }
    }

    $orderResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$orderResult) {
        throw new RuntimeException('Could not verify dyeing_batch_card creator column order: ' . $db->error);
    }
    $order = [];
    while ($column = $orderResult->fetch_assoc()) {
        $order[] = strtoupper($column['Field']);
    }
    $orderResult->free();

    $createdIndex = array_search('CREATED_DATE', $order, true);
    $didIndex = array_search('DID', $order, true);
    $dnameIndex = array_search('DNAME', $order, true);
    if ($createdIndex !== array_search('HEAT_SET', $order, true) + 1 &&
        !$db->query(
            'ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `CREATED_DATE` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `HEAT_SET`'
        )) {
        throw new RuntimeException('Could not position dyeing_batch_card CREATED_DATE: ' . $db->error);
    }

    $orderResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$orderResult) {
        throw new RuntimeException('Could not verify dyeing_batch_card creator column order: ' . $db->error);
    }
    $order = [];
    while ($column = $orderResult->fetch_assoc()) {
        $order[] = strtoupper($column['Field']);
    }
    $orderResult->free();
    $createdIndex = array_search('CREATED_DATE', $order, true);
    $didIndex = array_search('DID', $order, true);
    if ($didIndex !== $createdIndex + 1 &&
        !$db->query('ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `DID` VARCHAR(100) DEFAULT NULL AFTER `CREATED_DATE`')) {
        throw new RuntimeException('Could not position dyeing_batch_card DID: ' . $db->error);
    }

    $orderResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$orderResult) {
        throw new RuntimeException('Could not verify dyeing_batch_card creator column order: ' . $db->error);
    }
    $order = [];
    while ($column = $orderResult->fetch_assoc()) {
        $order[] = strtoupper($column['Field']);
    }
    $orderResult->free();
    $didIndex = array_search('DID', $order, true);
    $dnameIndex = array_search('DNAME', $order, true);
    if ($dnameIndex !== $didIndex + 1 &&
        !$db->query('ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `DNAME` VARCHAR(100) DEFAULT NULL AFTER `DID`')) {
        throw new RuntimeException('Could not position dyeing_batch_card DNAME: ' . $db->error);
    }
}

function dyeingBatchCardCreatorDetails($db, $username, $userType)
{
    $loginId = trim((string)$username);
    if ($loginId === '') {
        throw new RuntimeException('Could not determine the logged-in user ID.');
    }

    if ($userType === 'dyeing_operator_user') {
        $stmt = $db->prepare(
            'SELECT DUSER_OPERATOR_ID AS DID, DUSER_OPERATOR_ID AS DNAME
             FROM dyeing_operator_users
             WHERE DUSER_OPERATOR_ID = ?
             LIMIT 1'
        );
    } elseif ($userType === 'dyeing_operator') {
        $stmt = $db->prepare(
            'SELECT DY_OP_ID AS DID, DY_OP_NAME AS DNAME
             FROM dyeing_operator
             WHERE DY_OP_ID = ?
             LIMIT 1'
        );
    } else {
        $stmt = $db->prepare(
            'SELECT USER_ID AS DID, USER_NAME AS DNAME
             FROM users
             WHERE USER_ID = ?
             LIMIT 1'
        );
    }
    if (!$stmt) {
        throw new RuntimeException('Could not prepare batch creator lookup: ' . $db->error);
    }

    $stmt->bind_param('s', $loginId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not look up batch creator: ' . $error);
    }
    $result = $stmt->get_result();
    $creator = $result ? $result->fetch_assoc() : null;
    if ($result) {
        $result->free();
    }
    $stmt->close();

    if (!$creator || trim((string)$creator['DID']) === '') {
        throw new RuntimeException('The logged-in ID was not found in its user table.');
    }
    $creator['DID'] = trim((string)$creator['DID']);
    $creator['DNAME'] = trim((string)$creator['DNAME']);
    if ($creator['DNAME'] === '') {
        $creator['DNAME'] = $creator['DID'];
    }
    return $creator;
}

function ensureDyeingBatchQuantityColumns($db)
{
    $result = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$result) {
        throw new RuntimeException('Could not inspect dyeing_batch_card quantity columns: ' . $db->error);
    }

    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[strtoupper($column['Field'])] = strtolower($column['Type']);
    }
    $result->free();

    if (isset($columns['QTY']) && !isset($columns['KQTY'])) {
        if (!$db->query('ALTER TABLE `dyeing_batch_card` CHANGE COLUMN `QTY` `KQTY` DOUBLE DEFAULT NULL')) {
            throw new RuntimeException('Could not rename dyeing_batch_card QTY to KQTY: ' . $db->error);
        }
        unset($columns['QTY']);
        $columns['KQTY'] = 'double';
    } elseif (isset($columns['QTY']) && isset($columns['KQTY'])) {
        if (!isset($columns['RQTY'])) {
            if (!$db->query('ALTER TABLE `dyeing_batch_card` ADD COLUMN `RQTY` DOUBLE DEFAULT NULL')) {
                throw new RuntimeException('Could not add dyeing_batch_card RQTY: ' . $db->error);
            }
            $columns['RQTY'] = 'double';
        }
        if (!$db->query('UPDATE `dyeing_batch_card` SET `KQTY` = COALESCE(`KQTY`, `QTY`), `RQTY` = COALESCE(`RQTY`, `QTY`)')) {
            throw new RuntimeException('Could not migrate existing dyeing batch quantities: ' . $db->error);
        }
        if (!$db->query('ALTER TABLE `dyeing_batch_card` DROP COLUMN `QTY`')) {
            throw new RuntimeException('Could not remove legacy dyeing_batch_card QTY column: ' . $db->error);
        }
        unset($columns['QTY']);
    }

    if (!isset($columns['KQTY'])) {
        throw new RuntimeException('Neither QTY nor KQTY exists in dyeing_batch_card.');
    }
    foreach (['AQTY', 'RQTY'] as $quantityColumn) {
        if (isset($columns[$quantityColumn])) {
            continue;
        }
        if (!$db->query(
            'ALTER TABLE `dyeing_batch_card` ADD COLUMN `' . $quantityColumn . '` DOUBLE DEFAULT NULL'
        )) {
            throw new RuntimeException('Could not add dyeing_batch_card ' . $quantityColumn . ': ' . $db->error);
        }
        $columns[$quantityColumn] = 'double';
    }

    foreach (['KQTY', 'AQTY', 'RQTY'] as $quantityColumn) {
        if (!isset($columns[$quantityColumn]) || strpos($columns[$quantityColumn], 'double') === 0) {
            continue;
        }
        if (!$db->query(
            'ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `' . $quantityColumn . '` DOUBLE DEFAULT NULL'
        )) {
            throw new RuntimeException('Could not update dyeing_batch_card ' . $quantityColumn . ' storage: ' . $db->error);
        }
    }

    $previousQuantityColumn = 'RQTY';
    foreach (['BODY_QTY', 'RIB_QTY', 'NECK_QTY'] as $quantityColumn) {
        if (!isset($columns[$quantityColumn])) {
            if (!$db->query(
                'ALTER TABLE `dyeing_batch_card` ADD COLUMN `' . $quantityColumn .
                '` DOUBLE DEFAULT NULL AFTER `' . $previousQuantityColumn . '`'
            )) {
                throw new RuntimeException('Could not add dyeing_batch_card ' . $quantityColumn . ': ' . $db->error);
            }
            $columns[$quantityColumn] = 'double';
        } elseif (strpos($columns[$quantityColumn], 'double') !== 0) {
            if (!$db->query(
                'ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `' . $quantityColumn . '` DOUBLE DEFAULT NULL'
            )) {
                throw new RuntimeException('Could not update dyeing_batch_card ' . $quantityColumn . ' storage: ' . $db->error);
            }
        }
        $previousQuantityColumn = $quantityColumn;
    }

    if (!$db->query(
        'UPDATE `dyeing_batch_card`
         SET `RQTY` = COALESCE(`RQTY`, `KQTY`),
             `AQTY` = COALESCE(`AQTY`, GREATEST(COALESCE(`KQTY`, 0) - COALESCE(`RQTY`, `KQTY`, 0), 0))
         WHERE `RQTY` IS NULL OR `AQTY` IS NULL'
    )) {
        throw new RuntimeException('Could not initialize dyeing batch available quantities: ' . $db->error);
    }

    $orderResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$orderResult) {
        throw new RuntimeException('Could not verify dyeing_batch_card quantity column order: ' . $db->error);
    }
    $order = [];
    while ($column = $orderResult->fetch_assoc()) {
        $order[] = strtoupper($column['Field']);
    }
    $orderResult->free();

    if (array_search('AQTY', $order, true) !== array_search('KQTY', $order, true) + 1 &&
        !$db->query('ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `AQTY` DOUBLE DEFAULT NULL AFTER `KQTY`')) {
        throw new RuntimeException('Could not position dyeing_batch_card AQTY after KQTY: ' . $db->error);
    }

    $orderResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$orderResult) {
        throw new RuntimeException('Could not verify dyeing_batch_card quantity column order: ' . $db->error);
    }
    $order = [];
    while ($column = $orderResult->fetch_assoc()) {
        $order[] = strtoupper($column['Field']);
    }
    $orderResult->free();

    if (array_search('RQTY', $order, true) !== array_search('AQTY', $order, true) + 1 &&
        !$db->query('ALTER TABLE `dyeing_batch_card` MODIFY COLUMN `RQTY` DOUBLE DEFAULT NULL AFTER `AQTY`')) {
        throw new RuntimeException('Could not position dyeing_batch_card RQTY after AQTY: ' . $db->error);
    }
}

function ensureDyeingFTColumn($db, $table)
{
    $allowedTables = [
        'dyeing_batch_card',
        'knitting_batch_delivery',
        'dyeing_batch_verification',
        'dyeing_roll_verification',
        'dyeing_load',
        'dyeing_unload'
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported dyeing F/T table.');
    }

    $result = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$result) {
        throw new RuntimeException('Could not inspect ' . $table . ' F/T column: ' . $db->error);
    }
    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[strtoupper($column['Field'])] = $column;
    }
    $result->free();

    if ($table === 'dyeing_batch_card') {
        if (isset($columns['CATEGORY'], $columns['FT'])) {
            if (!$db->query(
                "UPDATE `dyeing_batch_card`
                 SET `FT` = COALESCE(NULLIF(`FT`, ''), `CATEGORY`)"
            )) {
                throw new RuntimeException('Could not migrate dyeing_batch_card F/T values: ' . $db->error);
            }
            if (!$db->query('ALTER TABLE `dyeing_batch_card` DROP COLUMN `CATEGORY`')) {
                throw new RuntimeException('Could not remove dyeing_batch_card CATEGORY: ' . $db->error);
            }
        } elseif (isset($columns['CATEGORY'])) {
            if (!$db->query(
                'ALTER TABLE `dyeing_batch_card` CHANGE COLUMN `CATEGORY` `FT` VARCHAR(100) DEFAULT NULL'
            )) {
                throw new RuntimeException('Could not rename dyeing_batch_card CATEGORY to FT: ' . $db->error);
            }
        } elseif (!isset($columns['FT']) && !$db->query(
            'ALTER TABLE `dyeing_batch_card` ADD COLUMN `FT` VARCHAR(100) DEFAULT NULL AFTER `COLOR`'
        )) {
            throw new RuntimeException('Could not add dyeing_batch_card FT: ' . $db->error);
        }
        return;
    }

    if (!isset($columns['FT']) && !$db->query(
        'ALTER TABLE `' . $table . '` ADD COLUMN `FT` VARCHAR(100) DEFAULT NULL AFTER `CATEGORY`'
    )) {
        throw new RuntimeException('Could not add FT to ' . $table . ': ' . $db->error);
    }

    if (isset($columns['CATEGORY']) && !$db->query(
        "UPDATE `" . $table . "`
         SET `FT` = TRIM(`CATEGORY`)
         WHERE (`FT` IS NULL OR TRIM(`FT`) = '')
           AND UPPER(TRIM(COALESCE(`CATEGORY`, ''))) IN ('BODY', 'RIB', 'NECK')"
    )) {
        throw new RuntimeException('Could not migrate F/T values in ' . $table . ': ' . $db->error);
    }
}

function ensureDyeingCountColumn($db, $table)
{
    $allowedTables = [
        'dyeing_batch_verification',
        'dyeing_roll_verification',
        'dyeing_load',
        'dyeing_unload'
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported dyeing count table.');
    }

    $result = $db->query('SHOW COLUMNS FROM `' . $table . '` LIKE \'DCOUNT\'');
    if (!$result) {
        throw new RuntimeException('Could not inspect ' . $table . ' DCOUNT column: ' . $db->error);
    }
    $exists = $result->num_rows > 0;
    $result->free();
    if (!$exists && !$db->query(
        'ALTER TABLE `' . $table . '` ADD COLUMN `DCOUNT` INT NOT NULL DEFAULT 1'
    )) {
        throw new RuntimeException('Could not add DCOUNT to ' . $table . ': ' . $db->error);
    }

    if ($table === 'dyeing_load' || $table === 'dyeing_unload') {
        $columns = [];
        $columnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        if (!$columnsResult) {
            throw new RuntimeException('Could not inspect ' . $table . ' column order: ' . $db->error);
        }
        while ($column = $columnsResult->fetch_assoc()) {
            $columns[] = strtoupper($column['Field']);
        }
        $columnsResult->free();
        $reprocessFields = [
            'DR_OWASH', 'DR_EBP', 'DR_FT', 'DR_LW', 'DR_RD', 'DR_OTHERS',
            'DR_ENZYME_BIOP', 'DR_FIXER', 'DR_LEVELLING', 'DR_REDY', 'DR_ENZYME', 'DR_BIOP'
        ];
        $presentReprocessFields = array_values(array_intersect($reprocessFields, $columns));
        $trailingFields = array_values(array_intersect(['CATEGORY', 'DOP', 'DID'], $columns));
        if ($presentReprocessFields) {
            $columnsBeforeReprocess = array_values(array_diff(
                $columns,
                array_merge(['DCOUNT'], $presentReprocessFields, $trailingFields)
            ));
            $anchor = end($columnsBeforeReprocess);
            if ($anchor === false) {
                throw new RuntimeException('Could not position dyeing reprocess fields after DCOUNT in ' . $table . '.');
            }
            if (array_search('DCOUNT', $columns, true) !== array_search($anchor, $columns, true) + 1) {
                positionDyeingColumnsAfter($db, $table, ['DCOUNT'], $anchor);
            }
            $columnsAfterCount = array_values(array_intersect($reprocessFields, $columns));
            positionDyeingColumnsAfter($db, $table, $columnsAfterCount, 'DCOUNT');
        } else {
            $columnsBeforeTrailingFields = array_values(array_diff(
                $columns,
                array_merge(['DCOUNT'], $trailingFields)
            ));
            $anchor = end($columnsBeforeTrailingFields);
            if ($anchor !== false &&
                array_search('DCOUNT', $columns, true) !== array_search($anchor, $columns, true) + 1) {
                positionDyeingColumnsAfter($db, $table, ['DCOUNT'], $anchor);
            }
        }
    }
    ensureDyeingTrailingColumns($db, $table);
}

function ensureDyeingUnloadStatusColumns($db)
{
    $result = $db->query('SHOW COLUMNS FROM `dyeing_unload`');
    if (!$result) {
        throw new RuntimeException('Could not inspect dyeing_unload status columns: ' . $db->error);
    }
    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[] = strtoupper($column['Field']);
    }
    $result->free();
    if (!in_array('DID', $columns, true)) {
        throw new RuntimeException('Could not position dyeing_unload status columns: DID is missing.');
    }

    if (!in_array('REDYEING', $columns, true) && !$db->query(
        'ALTER TABLE `dyeing_unload` ADD COLUMN `REDYEING` TINYINT(1) NOT NULL DEFAULT 0 AFTER `DID`'
    )) {
        throw new RuntimeException('Could not add REDYEING to dyeing_unload: ' . $db->error);
    }
    if (!in_array('FSTART', $columns, true) && !$db->query(
        'ALTER TABLE `dyeing_unload` ADD COLUMN `FSTART` TINYINT(1) NOT NULL DEFAULT 0 AFTER `REDYEING`'
    )) {
        throw new RuntimeException('Could not add FSTART to dyeing_unload: ' . $db->error);
    }

    positionDyeingColumnsAfter($db, 'dyeing_unload', ['REDYEING', 'FSTART'], 'DID');
    ensureDyeingTrailingColumns($db, 'dyeing_unload');
}

function positionDyeingColumnsAfter($db, $table, $fields, $after, $moveToLast = false)
{
    $result = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$result) {
        throw new RuntimeException('Could not inspect ' . $table . ' column order: ' . $db->error);
    }
    $columns = [];
    $columnDefinitions = [];
    while ($column = $result->fetch_assoc()) {
        $name = strtoupper($column['Field']);
        $columns[] = $name;

        $definition = '`' . $column['Field'] . '` ' . $column['Type'];
        if (!empty($column['Collation'])) {
            $definition .= ' COLLATE ' . $column['Collation'];
        }
        $definition .= strtoupper($column['Null']) === 'YES' ? ' NULL' : ' NOT NULL';
        if ($column['Default'] !== null) {
            $default = (string) $column['Default'];
            if (preg_match('/^CURRENT_TIMESTAMP(?:\\(\\d*\\))?$/i', $default)) {
                $definition .= ' DEFAULT ' . $default;
            } elseif (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|bit)/i', $column['Type'])) {
                $definition .= ' DEFAULT ' . $default;
            } else {
                $definition .= " DEFAULT '" . $db->real_escape_string($default) . "'";
            }
        }
        if (!empty($column['Extra']) && stripos($column['Extra'], 'DEFAULT_GENERATED') === false) {
            $definition .= ' ' . $column['Extra'];
        }
        if (!empty($column['Comment'])) {
            $definition .= " COMMENT '" . $db->real_escape_string($column['Comment']) . "'";
        }
        $columnDefinitions[$name] = $definition;
    }
    $result->free();

    $after = strtoupper($after);
    if (!in_array($after, $columns, true)) {
        throw new RuntimeException('Could not position columns in ' . $table . ': anchor ' . $after . ' is missing.');
    }

    foreach ($fields as $field) {
        $field = strtoupper($field);
        if (!in_array($field, $columns, true)) {
            throw new RuntimeException('Could not position columns in ' . $table . ': ' . $field . ' is missing.');
        }
        $fieldIndex = array_search($field, $columns, true);
        $afterIndex = array_search($after, $columns, true);
        if (($moveToLast && $fieldIndex === count($columns) - 1) ||
            (!$moveToLast && $fieldIndex === $afterIndex + 1)) {
            $after = $field;
            continue;
        }
        if (!$db->query(
            'ALTER TABLE `' . $table . '` MODIFY COLUMN ' . $columnDefinitions[$field] . ' AFTER `' . $after . '`'
        )) {
            throw new RuntimeException('Could not position ' . $field . ' in ' . $table . ': ' . $db->error);
        }
        array_splice($columns, $fieldIndex, 1);
        $afterIndex = array_search($after, $columns, true);
        array_splice($columns, $afterIndex + 1, 0, [$field]);
        $after = $field;
    }
}

function ensureDyeingProcessColumnOrder($db, $table)
{
    $processFields = dyeingProcessFieldNames();
    if ($table === 'knitting_batch_delivery' || $table === 'dyeing_batch_verification') {
        positionDyeingColumnsAfter($db, $table, ['SHEARING', 'SINGEING', 'HEAT_SET'], 'OTHERS');
    } elseif ($table === 'dyeing_load' || $table === 'dyeing_unload') {
        $columnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        if (!$columnsResult) {
            throw new RuntimeException('Could not inspect ' . $table . ' column order: ' . $db->error);
        }
        $columns = [];
        while ($column = $columnsResult->fetch_assoc()) {
            $columns[] = strtoupper($column['Field']);
        }
        $columnsResult->free();
        if (in_array('DCOUNT', $columns, true)) {
            ensureDyeingCountColumn($db, $table);
        }
    } elseif ($table === 'dyeing_roll_verification') {
        positionDyeingColumnsAfter(
            $db,
            $table,
            array_merge($processFields, ['DCOUNT', 'CREATEDAT', 'DOP', 'DID']),
            'FT'
        );
    }
    ensureDyeingTrailingColumns($db, $table);
}

function ensureDyeingTrailingColumns($db, $table)
{
    $allowedTables = [
        'knitting_batch_delivery',
        'dyeing_batch_verification',
        'dyeing_roll_verification',
        'dyeing_load',
        'dyeing_unload'
    ];
    if (!in_array($table, $allowedTables, true)) {
        return;
    }

    $result = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$result) {
        throw new RuntimeException('Could not inspect ' . $table . ' trailing columns: ' . $db->error);
    }

    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[] = strtoupper($column['Field']);
    }
    $result->free();

    $trailingFields = array_values(array_intersect(['CATEGORY', 'DOP', 'DID', 'REDYEING', 'FSTART'], $columns));
    if (!$trailingFields ||
        array_slice($columns, -count($trailingFields)) === $trailingFields) {
        return;
    }

    foreach ($trailingFields as $field) {
        $currentColumnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        if (!$currentColumnsResult) {
            throw new RuntimeException('Could not inspect ' . $table . ' trailing columns: ' . $db->error);
        }
        $currentColumns = [];
        while ($column = $currentColumnsResult->fetch_assoc()) {
            $currentColumns[] = strtoupper($column['Field']);
        }
        $currentColumnsResult->free();

        $lastColumn = end($currentColumns);
        if ($lastColumn !== false && $lastColumn !== $field) {
            positionDyeingColumnsAfter($db, $table, [$field], $lastColumn, true);
        }
    }
}

function ensureDyeingOriginalMachineColumn($db)
{
    $result = $db->query("SHOW COLUMNS FROM `dyeing_load` LIKE 'OMCNO'");
    if (!$result) {
        throw new RuntimeException('Could not inspect dyeing_load OMCNO column: ' . $db->error);
    }
    $columnExists = $result->num_rows > 0;
    $result->free();

    if (!$columnExists && !$db->query(
        'ALTER TABLE `dyeing_load` ADD COLUMN `OMCNO` VARCHAR(100) DEFAULT NULL AFTER `COLOR`'
    )) {
        throw new RuntimeException('Could not add OMCNO to dyeing_load: ' . $db->error);
    }
}

function ensureDyeingCategoryQuantityColumns($db, $table)
{
    $allowedTables = [
        'knitting_batch_delivery',
        'dyeing_batch_verification',
        'dyeing_roll_verification',
        'dyeing_load',
        'dyeing_unload'
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported dyeing category quantity table.');
    }

    $columnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$columnsResult) {
        throw new RuntimeException('Could not inspect ' . $table . ' category quantity columns: ' . $db->error);
    }
    $columns = [];
    while ($column = $columnsResult->fetch_assoc()) {
        $columns[] = strtoupper($column['Field']);
    }
    $columnsResult->free();
    if (!in_array('QTY', $columns, true) || !in_array('FT', $columns, true)) {
        throw new RuntimeException('Could not add category quantities to ' . $table . ': QTY or FT is missing.');
    }

    $afterColumn = 'QTY';
    foreach (['BODY_QTY', 'RIB_QTY', 'NECK_QTY'] as $quantityColumn) {
        if (!in_array($quantityColumn, $columns, true)) {
            if (!$db->query(
                'ALTER TABLE `' . $table . '` ADD COLUMN `' . $quantityColumn .
                '` DOUBLE DEFAULT NULL AFTER `' . $afterColumn . '`'
            )) {
                throw new RuntimeException('Could not add ' . $quantityColumn . ' to ' . $table . ': ' . $db->error);
            }
            $columns[] = $quantityColumn;
        }
        $afterColumn = $quantityColumn;
    }

    $category = "UPPER(TRIM(COALESCE(`FT`, '')))";
    $quantity = "CAST(NULLIF(TRIM(`QTY`), '') AS DECIMAL(12,3))";
    $backfillSql = 'UPDATE `' . $table . '`
        SET `BODY_QTY` = CASE WHEN ' . $category . " = 'BODY' THEN COALESCE(`BODY_QTY`, " . $quantity . ')
                              ELSE COALESCE(`BODY_QTY`, 0) END,
            `RIB_QTY` = CASE WHEN ' . $category . " = 'RIB' THEN COALESCE(`RIB_QTY`, " . $quantity . ')
                             ELSE COALESCE(`RIB_QTY`, 0) END,
            `NECK_QTY` = CASE WHEN ' . $category . " = 'NECK' THEN COALESCE(`NECK_QTY`, " . $quantity . ')
                              ELSE COALESCE(`NECK_QTY`, 0) END
        WHERE ' . $category . " IN ('BODY', 'RIB', 'NECK')
          AND TRIM(`QTY`) REGEXP '^[0-9]+([.][0-9]+)?$'
          AND (`BODY_QTY` IS NULL OR `RIB_QTY` IS NULL OR `NECK_QTY` IS NULL)";
    if (!$db->query($backfillSql)) {
        throw new RuntimeException('Could not backfill category quantities in ' . $table . ': ' . $db->error);
    }

}

function dyeingCategoryQuantityValues($category, $quantity)
{
    $values = [
        'BODY_QTY' => null,
        'RIB_QTY' => null,
        'NECK_QTY' => null
    ];
    $category = strtoupper(trim((string)$category));
    if (!in_array($category, ['BODY', 'RIB', 'NECK'], true)) {
        return $values;
    }
    if (!is_numeric($quantity) || !is_finite((float)$quantity) || (float)$quantity < 0) {
        throw new InvalidArgumentException('Dyeing roll quantity must be a non-negative number.');
    }

    $values['BODY_QTY'] = $category === 'BODY' ? round((float)$quantity, 3) : 0;
    $values['RIB_QTY'] = $category === 'RIB' ? round((float)$quantity, 3) : 0;
    $values['NECK_QTY'] = $category === 'NECK' ? round((float)$quantity, 3) : 0;
    return $values;
}

function dyeingProcessQuantity($row)
{
    $category = strtoupper(trim((string)($row['FT'] ?? '')));
    $quantityColumns = [
        'BODY' => 'BODY_QTY',
        'RIB' => 'RIB_QTY',
        'NECK' => 'NECK_QTY'
    ];
    if (!isset($quantityColumns[$category])) {
        throw new InvalidArgumentException('Dyeing row has an unsupported F/T quantity category.');
    }

    $quantity = $row[$quantityColumns[$category]] ?? null;
    if (!is_numeric($quantity) || !is_finite((float)$quantity) || (float)$quantity < 0) {
        throw new InvalidArgumentException('Dyeing row has an invalid category quantity.');
    }
    return round((float)$quantity, 3);
}

function dyeingProcessQuantitySql($alias = '')
{
    $alias = trim((string)$alias);
    if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        throw new InvalidArgumentException('Invalid SQL alias for dyeing quantity.');
    }
    $prefix = $alias === '' ? '' : '`' . $alias . '`.';
    $category = 'UPPER(TRIM(COALESCE(' . $prefix . '`FT`, \'\')))';
    return "CASE " . $category . "
        WHEN 'BODY' THEN COALESCE(" . $prefix . "`BODY_QTY`, 0)
        WHEN 'RIB' THEN COALESCE(" . $prefix . "`RIB_QTY`, 0)
        WHEN 'NECK' THEN COALESCE(" . $prefix . "`NECK_QTY`, 0)
        ELSE 0
    END";
}

function ensureDyeingReprocessColumns($db, $table = 'dyeing_batch_verification')
{
    $allowedTables = ['dyeing_batch_verification', 'dyeing_unload'];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported dyeing reprocess table.');
    }

    $columns = [
        'DR_OWASH' => "VARCHAR(1) NOT NULL DEFAULT ''",
        'DR_EBP' => "VARCHAR(1) NOT NULL DEFAULT ''",
        'DR_FT' => "VARCHAR(1) NOT NULL DEFAULT ''",
        'DR_LW' => "VARCHAR(1) NOT NULL DEFAULT ''",
        'DR_RD' => "VARCHAR(1) NOT NULL DEFAULT ''",
        'DR_OTHERS' => "VARCHAR(500) NOT NULL DEFAULT ''"
    ];
    ensureDyeingCountColumn($db, $table);

    $result = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$result) {
        throw new RuntimeException('Could not inspect ' . $table . ' reprocess columns: ' . $db->error);
    }

    $existing = [];
    while ($column = $result->fetch_assoc()) {
        $existing[strtoupper($column['Field'])] = true;
    }
    $result->free();

    foreach ($columns as $name => $definition) {
        if (isset($existing[$name])) {
            continue;
        }
        if (!$db->query(
            'ALTER TABLE `' . $table . '` ADD COLUMN `' . $name . '` ' . $definition
        )) {
            throw new RuntimeException('Could not add ' . $name . ' to ' . $table . ': ' . $db->error);
        }
    }

    $legacyFields = [
        'DR_ENZYME_BIOP' => 'DR_EBP',
        'DR_ENZYME' => 'DR_EBP',
        'DR_BIOP' => 'DR_EBP',
        'DR_FIXER' => 'DR_FT',
        'DR_LEVELLING' => 'DR_LW',
        'DR_REDY' => 'DR_RD'
    ];
    foreach ($legacyFields as $legacy => $target) {
        if (!isset($existing[$legacy])) {
            continue;
        }
        if (!$db->query(
            "UPDATE `" . $table . "`
             SET `" . $target . "` = `" . $legacy . "`
             WHERE (`" . $target . "` IS NULL OR TRIM(`" . $target . "`) = '')
               AND `" . $legacy . "` IS NOT NULL AND TRIM(`" . $legacy . "`) <> ''"
        )) {
            throw new RuntimeException('Could not migrate ' . $legacy . ' to ' . $target . ' in ' . $table . ': ' . $db->error);
        }
        if (!$db->query('ALTER TABLE `' . $table . '` DROP COLUMN `' . $legacy . '`')) {
            throw new RuntimeException('Could not remove legacy ' . $legacy . ' column from ' . $table . ': ' . $db->error);
        }
    }

    positionDyeingColumnsAfter($db, $table, array_keys($columns), 'DCOUNT');
}

function ensureDyeingProcessColumns($db, $table)
{
    $allowedTables = [
        'dyeing_batch_card',
        'knitting_batch_delivery',
        'dyeing_batch_verification',
        'dyeing_load',
        'dyeing_unload',
        'dyeing_roll_verification'
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported dyeing process table.');
    }

    ensureDyeingFTColumn($db, $table);
    if (in_array($table, [
        'dyeing_batch_verification',
        'dyeing_roll_verification',
        'dyeing_load',
        'dyeing_unload'
    ], true)) {
        ensureDyeingBatchLineIdColumn($db, $table);
    }

    $columnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$columnsResult) {
        throw new RuntimeException('Could not inspect ' . $table . ' columns: ' . $db->error);
    }
    $columns = [];
    while ($column = $columnsResult->fetch_assoc()) {
        $columns[] = strtoupper($column['Field']);
    }
    $columnsResult->free();

    $processFields = dyeingProcessFieldNames();
    foreach ($processFields as $field) {
        if (in_array($field, $columns, true)) {
            continue;
        }
        if (!$db->query(
            'ALTER TABLE `' . $table . '` ADD COLUMN `' . $field . '` VARCHAR(100) DEFAULT NULL'
        )) {
            throw new RuntimeException('Could not add ' . $field . ' to ' . $table . ': ' . $db->error);
        }
    }
    ensureDyeingProcessColumnOrder($db, $table);

    $sources = [
        'knitting_batch_delivery' => 'dyeing_batch_card',
        'dyeing_batch_verification' => 'knitting_batch_delivery',
        'dyeing_load' => 'dyeing_batch_verification',
        'dyeing_unload' => 'dyeing_load',
        'dyeing_roll_verification' => 'dyeing_batch_verification'
    ];
    if (!isset($sources[$table])) {
        return;
    }

    $sourceColumnsResult = $db->query('SHOW COLUMNS FROM `' . $sources[$table] . '`');
    if (!$sourceColumnsResult) {
        throw new RuntimeException('Could not inspect ' . $sources[$table] . ' columns: ' . $db->error);
    }
    $sourceColumns = [];
    while ($column = $sourceColumnsResult->fetch_assoc()) {
        $sourceColumns[] = strtoupper($column['Field']);
    }
    $sourceColumnsResult->free();
    $targetColumnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$targetColumnsResult) {
        throw new RuntimeException('Could not inspect ' . $table . ' columns: ' . $db->error);
    }
    $targetColumns = [];
    while ($column = $targetColumnsResult->fetch_assoc()) {
        $targetColumns[] = strtoupper($column['Field']);
    }
    $targetColumnsResult->free();

    $fieldsToBackfill = array_values(array_intersect(
        array_merge($processFields, ['FT']),
        $sourceColumns,
        $targetColumns
    ));
    if (!$fieldsToBackfill) {
        ensureDyeingProcessColumnOrder($db, $table);
        ensureDyeingCategoryQuantityColumns($db, $table);
        return;
    }

    $sourceFields = [];
    $assignments = [];
    $emptyChecks = [];
    foreach ($fieldsToBackfill as $field) {
        $sourceFields[] = 'MAX(`' . $field . '`) AS `' . $field . '`';
        $assignments[] = '`destination`.`' . $field . '` = CASE
            WHEN `destination`.`' . $field . '` IS NULL OR `destination`.`' . $field . '` = \'\'
            THEN `source`.`' . $field . '`
            ELSE `destination`.`' . $field . '`
        END';
        $emptyChecks[] = '(`destination`.`' . $field . '` IS NULL OR `destination`.`' . $field . '` = \'\')';
    }
    $sourceTable = $sources[$table];
    if (in_array('BATCH_LINE_ID', $targetColumns, true) &&
        in_array('BATCH_LINE_ID', $sourceColumns, true)) {
        $backfillSql = 'UPDATE `' . $table . '` AS `destination`
            INNER JOIN (
                SELECT `BCARD`, `BATCH_LINE_ID`, ' . implode(', ', $sourceFields) . '
                FROM `' . $sourceTable . '`
                WHERE `BATCH_LINE_ID` IS NOT NULL
                GROUP BY `BCARD`, `BATCH_LINE_ID`
            ) AS `source`
                ON TRIM(`source`.`BCARD`) = TRIM(`destination`.`BCARD`)
                AND `source`.`BATCH_LINE_ID` = `destination`.`BATCH_LINE_ID`
            SET ' . implode(', ', $assignments) . '
            WHERE (' . implode(' OR ', $emptyChecks) . ')';
    } elseif ($table === 'knitting_batch_delivery' &&
        in_array('BATCH_LINE_ID', $targetColumns, true) &&
        in_array('DBCTID', $sourceColumns, true)) {
        $backfillSql = 'UPDATE `' . $table . '` AS `destination`
            INNER JOIN (
                SELECT `DBCTID`, ' . implode(', ', $sourceFields) . '
                FROM `' . $sourceTable . '`
                GROUP BY `DBCTID`
            ) AS `source`
                ON `source`.`DBCTID` = `destination`.`BATCH_LINE_ID`
            SET ' . implode(', ', $assignments) . '
            WHERE (' . implode(' OR ', $emptyChecks) . ')';
    } elseif (in_array('ROLL', $sourceColumns, true) && in_array('ROLL', $targetColumns, true)) {
        $backfillSql = 'UPDATE `' . $table . '` AS `destination`
            INNER JOIN (
                SELECT `BCARD`, `ROLL`, ' . implode(', ', $sourceFields) . '
                FROM `' . $sourceTable . '`
                GROUP BY `BCARD`, `ROLL`
            ) AS `source`
                ON TRIM(`source`.`BCARD`) = TRIM(`destination`.`BCARD`)
                AND TRIM(`source`.`ROLL`) = TRIM(`destination`.`ROLL`)
            SET ' . implode(', ', $assignments) . '
            WHERE (' . implode(' OR ', $emptyChecks) . ')';
    } else {
        throw new RuntimeException('Could not find a safe key to backfill dyeing process fields in ' . $table . '.');
    }
    if (!$db->query($backfillSql)) {
        throw new RuntimeException('Could not backfill dyeing process fields in ' . $table . ': ' . $db->error);
    }
    ensureDyeingProcessColumnOrder($db, $table);
    ensureDyeingCategoryQuantityColumns($db, $table);
}

function ensureDyeingBatchLineSchema($db)
{
    $batchResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
    if (!$batchResult) {
        throw new RuntimeException('Could not inspect dyeing_batch_card columns: ' . $db->error);
    }
    $batchColumns = [];
    while ($column = $batchResult->fetch_assoc()) {
        $batchColumns[] = strtoupper($column['Field']);
    }
    $batchResult->free();

    $deliveryTableResult = $db->query("SHOW TABLES LIKE 'knitting_batch_delivery'");
    if (!$deliveryTableResult) {
        throw new RuntimeException('Could not check the dyeing batch delivery table: ' . $db->error);
    }
    $deliveryTableExists = $deliveryTableResult->num_rows > 0;
    $deliveryTableResult->free();

    if ($deliveryTableExists) {
        $deliveryResult = $db->query('SHOW COLUMNS FROM `knitting_batch_delivery`');
        if (!$deliveryResult) {
            throw new RuntimeException('Could not inspect knitting_batch_delivery columns: ' . $db->error);
        }
        $deliveryColumns = [];
        while ($column = $deliveryResult->fetch_assoc()) {
            $deliveryColumns[] = strtoupper($column['Field']);
        }
        $deliveryResult->free();

        if (!in_array('BATCH_LINE_ID', $deliveryColumns, true)) {
            if (!$db->query(
                'ALTER TABLE `knitting_batch_delivery` ADD COLUMN `BATCH_LINE_ID` INT(11) DEFAULT NULL AFTER `BCARD`'
            )) {
                throw new RuntimeException('Could not add BATCH_LINE_ID to knitting_batch_delivery: ' . $db->error);
            }
            $deliveryColumns[] = 'BATCH_LINE_ID';
        }
        if (in_array('ROLL', $deliveryColumns, true)) {
            $rollResult = $db->query("SHOW COLUMNS FROM `knitting_batch_delivery` LIKE 'ROLL'");
            if (!$rollResult) {
                throw new RuntimeException('Could not inspect delivery ROLL column: ' . $db->error);
            }
            $rollColumn = $rollResult->fetch_assoc();
            $rollResult->free();
            if ($rollColumn && strtoupper($rollColumn['Null']) !== 'YES' &&
                !$db->query('ALTER TABLE `knitting_batch_delivery` MODIFY COLUMN `ROLL` VARCHAR(50) DEFAULT NULL')) {
                throw new RuntimeException('Could not allow empty delivery ROLL values: ' . $db->error);
            }
        }

        $lineIndexResult = $db->query(
            "SHOW INDEX FROM `knitting_batch_delivery` WHERE Key_name = 'idx_dyeing_delivery_line'"
        );
        if (!$lineIndexResult) {
            throw new RuntimeException('Could not inspect the delivery line index: ' . $db->error);
        }
        $hasLineIndex = $lineIndexResult->num_rows > 0;
        $lineIndexResult->free();
        if (!$hasLineIndex && !$db->query(
            'ALTER TABLE `knitting_batch_delivery` ADD INDEX `idx_dyeing_delivery_line` (`BCARD`, `BATCH_LINE_ID`)'
        )) {
            throw new RuntimeException('Could not add the delivery line index: ' . $db->error);
        }

        if (in_array('ROLL', $batchColumns, true) && in_array('ROLL', $deliveryColumns, true)) {
            $backfillSql = 'UPDATE `knitting_batch_delivery` AS `delivery`
                INNER JOIN `dyeing_batch_card` AS `batch`
                    ON TRIM(`batch`.`BCARD`) = TRIM(`delivery`.`BCARD`)
                    AND TRIM(`batch`.`ROLL`) = TRIM(`delivery`.`ROLL`)
                SET `delivery`.`BATCH_LINE_ID` = `batch`.`DBCTID`
                WHERE `delivery`.`BATCH_LINE_ID` IS NULL
                  AND `delivery`.`ROLL` IS NOT NULL
                  AND TRIM(`delivery`.`ROLL`) <> \'\'';
            if (!$db->query($backfillSql)) {
                throw new RuntimeException('Could not map legacy delivery rows to fabric lines: ' . $db->error);
            }
        }
    }

    foreach (['ROLL', 'RACK'] as $columnName) {
        if (in_array($columnName, $batchColumns, true) &&
            !$db->query('ALTER TABLE `dyeing_batch_card` DROP COLUMN `' . $columnName . '`')) {
            throw new RuntimeException('Could not remove dyeing_batch_card ' . $columnName . ' column: ' . $db->error);
        }
    }
}

function ensureDyeingBatchLineIdColumn($db, $table)
{
    $sourceTables = [
        'dyeing_batch_verification' => 'knitting_batch_delivery',
        'dyeing_roll_verification' => 'dyeing_batch_verification',
        'dyeing_load' => 'dyeing_batch_verification',
        'dyeing_unload' => 'dyeing_load'
    ];
    if (!isset($sourceTables[$table])) {
        throw new InvalidArgumentException('Unsupported dyeing batch line table.');
    }

    $columnResult = $db->query('SHOW COLUMNS FROM `' . $table . '` LIKE \'BATCH_LINE_ID\'');
    if (!$columnResult) {
        throw new RuntimeException('Could not inspect ' . $table . ' BATCH_LINE_ID column: ' . $db->error);
    }
    $hasLineId = $columnResult->num_rows > 0;
    $columnResult->free();
    if (!$hasLineId && !$db->query(
        'ALTER TABLE `' . $table . '` ADD COLUMN `BATCH_LINE_ID` INT(11) DEFAULT NULL AFTER `BCARD`'
    )) {
        throw new RuntimeException('Could not add BATCH_LINE_ID to ' . $table . ': ' . $db->error);
    }

    $sourceTable = $sourceTables[$table];
    $sourceColumnsResult = $db->query('SHOW COLUMNS FROM `' . $sourceTable . '`');
    if (!$sourceColumnsResult) {
        throw new RuntimeException('Could not inspect ' . $sourceTable . ' columns: ' . $db->error);
    }
    $sourceColumns = [];
    while ($column = $sourceColumnsResult->fetch_assoc()) {
        $sourceColumns[] = strtoupper($column['Field']);
    }
    $sourceColumnsResult->free();
    $tableColumnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$tableColumnsResult) {
        throw new RuntimeException('Could not inspect ' . $table . ' columns: ' . $db->error);
    }
    $tableColumns = [];
    while ($column = $tableColumnsResult->fetch_assoc()) {
        $tableColumns[] = strtoupper($column['Field']);
    }
    $tableColumnsResult->free();
    if (!in_array('BATCH_LINE_ID', $sourceColumns, true) ||
        !in_array('ROLL', $sourceColumns, true) || !in_array('ROLL', $tableColumns, true)) {
        return;
    }

    $backfillSql = 'UPDATE `' . $table . '` AS `destination`
        INNER JOIN `' . $sourceTable . '` AS `source`
            ON TRIM(`source`.`BCARD`) = TRIM(`destination`.`BCARD`)
            AND TRIM(`source`.`ROLL`) = TRIM(`destination`.`ROLL`)
        SET `destination`.`BATCH_LINE_ID` = `source`.`BATCH_LINE_ID`
        WHERE `destination`.`BATCH_LINE_ID` IS NULL
          AND `source`.`BATCH_LINE_ID` IS NOT NULL
          AND `destination`.`ROLL` IS NOT NULL
      AND TRIM(`destination`.`ROLL`) <> \'\'
      AND 1 = (
          SELECT COUNT(DISTINCT `source_check`.`BATCH_LINE_ID`)
          FROM `' . $sourceTable . '` AS `source_check`
          WHERE TRIM(`source_check`.`BCARD`) = TRIM(`destination`.`BCARD`)
            AND TRIM(`source_check`.`ROLL`) = TRIM(`destination`.`ROLL`)
      )';
    if (!$db->query($backfillSql)) {
        throw new RuntimeException('Could not backfill BATCH_LINE_ID in ' . $table . ': ' . $db->error);
    }
}
