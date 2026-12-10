<?php
$host = 'localhost';
$dbname = 'bellavista_db';
$username = 'root';
$password = ''; // Update if your MySQL uses a password or custom port (e.g. ;port=3307)

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);

    if (!function_exists('userTableForRole')) {
    function userTableForRole(string $role): string {
        switch ($role) {
            case 'guest': return 'user_guest';
            case 'manager': return 'user_manager';
            case 'owner': return 'user_owner';
            case 'staff':
            case 'front_desk': return 'user_staff';
            default: throw new InvalidArgumentException('Unsupported user role.');
        }
    }

    function createRoleUser(PDO $pdo, string $role, array $fields): int {
        $table = userTableForRole($role);
        $email = trim((string)($fields['email'] ?? ''));
        if ($email === '') {
            throw new InvalidArgumentException('A user email is required.');
        }

        $allowed = [
            'user_id', 'full_name', 'email', 'phone', 'password', 'role', 'created_at',
            'staff_pass_vault', 'birthday', 'id_front_path', 'id_back_path',
            'id_verified_at', 'first_name', 'middle_initial', 'last_name', 'suffix',
            'password_vault', 'password_hash', 'status'
        ];
        $fields = array_intersect_key($fields, array_flip($allowed));
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare("INSERT INTO user_id_sequence (email) VALUES (?)")->execute([$email]);
            $userId = (int)$pdo->lastInsertId();
            unset($fields['user_id']);
            $fields['role'] = $role;
            $columns = array_keys($fields);
            $sql = "INSERT INTO {$table} (user_id, " . implode(', ', $columns) . ") VALUES (?, "
                . implode(', ', array_fill(0, count($columns), '?')) . ")";
            $pdo->prepare($sql)->execute(array_merge([$userId], array_values($fields)));
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $userId;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    function updateRoleUser(PDO $pdo, int $userId, array $fields): bool {
        $stmt = $pdo->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $role = $stmt->fetchColumn();
        if (!$role) {
            return false;
        }

        $table = userTableForRole((string)$role);
        $allowed = ['full_name', 'phone', 'password', 'staff_pass_vault', 'birthday',
            'id_front_path', 'id_back_path', 'id_verified_at', 'first_name', 'middle_initial',
            'last_name', 'suffix', 'password_vault', 'password_hash', 'status'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        if (!$fields) {
            return false;
        }

        $assignments = implode(', ', array_map(static function ($column) {
            return "{$column} = ?";
        }, array_keys($fields)));
        $values = array_values($fields);
        $values[] = $userId;
        $update = $pdo->prepare("UPDATE {$table} SET {$assignments} WHERE user_id = ?");
        return $update->execute($values);
    }

    function changeRoleUser(PDO $pdo, int $userId, string $newRole, array $updates = []): bool {
        $source = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1");
        $source->execute([$userId]);
        $user = $source->fetch();
        if (!$user) {
            return false;
        }

        $oldTable = userTableForRole((string)$user['role']);
        $newTable = userTableForRole($newRole);
        $user['role'] = $newRole;
        foreach ($updates as $column => $value) {
            if (in_array($column, ['status'], true)) {
                $user[$column] = $value;
            }
        }

        if ($oldTable === $newTable) {
            $fields = ['role' => $newRole] + $updates;
            $allowed = ['role', 'status'];
            $fields = array_intersect_key($fields, array_flip($allowed));
            $assignments = implode(', ', array_map(static function ($column) {
                return "{$column} = ?";
            }, array_keys($fields)));
            $values = array_values($fields);
            $values[] = $userId;
            return $pdo->prepare("UPDATE {$oldTable} SET {$assignments} WHERE user_id = ?")->execute($values);
        }

        $columns = [
            'user_id', 'full_name', 'email', 'phone', 'password', 'role', 'created_at',
            'staff_pass_vault', 'birthday', 'id_front_path', 'id_back_path', 'id_verified_at',
            'first_name', 'middle_initial', 'last_name', 'suffix', 'password_vault',
            'password_hash', 'status'
        ];
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $user[$column] ?? null;
        }

        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare("INSERT INTO {$newTable} (" . implode(', ', $columns) . ") VALUES ("
                . implode(', ', array_fill(0, count($columns), '?')) . ")");
            $insert->execute(array_values($values));
            $pdo->prepare("DELETE FROM {$oldTable} WHERE user_id = ?")->execute([$userId]);
            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    function deleteRoleUser(PDO $pdo, int $userId, array $allowedRoles = []): bool {
        $stmt = $pdo->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $role = $stmt->fetchColumn();
        if (!$role || ($allowedRoles && !in_array($role, $allowedRoles, true))) {
            return false;
        }
        $table = userTableForRole((string)$role);
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $deleted = $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$userId]);
            $pdo->prepare("UPDATE user_id_sequence SET email = NULL WHERE user_id = ?")->execute([$userId]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $deleted;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    function ensureRoleUserTables(PDO $pdo): void {
        $columns = "
            user_id INT NOT NULL PRIMARY KEY,
            full_name VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            phone VARCHAR(30) NULL,
            password VARCHAR(255) NULL,
            role VARCHAR(20) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            staff_pass_vault TEXT NULL,
            birthday DATE NULL,
            id_front_path VARCHAR(255) NULL,
            id_back_path VARCHAR(255) NULL,
            id_verified_at DATETIME NULL,
            first_name VARCHAR(100) NULL,
            middle_initial VARCHAR(20) NULL,
            last_name VARCHAR(100) NULL,
            suffix VARCHAR(20) NULL,
            password_vault TEXT NULL,
            password_hash VARCHAR(255) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active'
        ";
        foreach (['user_guest', 'user_staff', 'user_manager', 'user_owner'] as $table) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$table} ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_id_sequence (
            user_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NULL UNIQUE
        ) ENGINE=InnoDB");

        $check = $pdo->prepare("SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'");
        $check->execute();
        $usersType = $check->fetchColumn();

        if ($usersType === 'BASE TABLE') {
            $legacyCheck = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users_legacy'");
            if ((int)$legacyCheck->fetchColumn() > 0) {
                throw new RuntimeException('Both users and users_legacy exist; resolve the incomplete user-table migration before continuing.');
            }

            $legacyColumns = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            $rows = $pdo->query("SELECT * FROM users")->fetchAll();
            $destColumns = [
                'user_id', 'full_name', 'email', 'phone', 'password', 'role', 'created_at',
                'staff_pass_vault', 'birthday', 'id_front_path', 'id_back_path', 'id_verified_at',
                'first_name', 'middle_initial', 'last_name', 'suffix', 'password_vault',
                'password_hash', 'status'
            ];
            $insertSql = [];
            foreach (['user_guest', 'user_staff', 'user_manager', 'user_owner'] as $table) {
                $insertSql[$table] = $pdo->prepare("INSERT IGNORE INTO {$table} (" . implode(', ', $destColumns) . ") VALUES ("
                    . implode(', ', array_fill(0, count($destColumns), '?')) . ")");
            }

            foreach ($rows as $row) {
                $role = strtolower((string)($row['role'] ?? 'guest'));
                if (!in_array($role, ['guest', 'staff', 'front_desk', 'manager', 'owner'], true)) {
                    throw new RuntimeException("Cannot migrate unsupported user role '{$role}'.");
                }
                if (
                    (!in_array('password', $legacyColumns, true) || empty($row['password'])) &&
                    in_array('password_hash', $legacyColumns, true)
                ) {
                    $row['password'] = $row['password_hash'];
                }
                foreach ($destColumns as $column) {
                    if (!array_key_exists($column, $row)) {
                        if ($column === 'full_name' || $column === 'email') {
                            $row[$column] = '';
                        } elseif ($column === 'status') {
                            $row[$column] = 'active';
                        } elseif ($column === 'created_at') {
                            $row[$column] = date('Y-m-d H:i:s');
                        } else {
                            $row[$column] = null;
                        }
                    }
                }
                if ($row['status'] === null) {
                    $row['status'] = 'active';
                }
                if ($row['created_at'] === null) {
                    $row['created_at'] = date('Y-m-d H:i:s');
                }
                $table = userTableForRole($role);
                $insertSql[$table]->execute(array_map(static function ($column) use ($row) {
                    return $row[$column];
                }, $destColumns));
            }
            $pdo->exec("RENAME TABLE users TO users_legacy");
        } elseif ($usersType === false) {
            $pdo->exec("CREATE VIEW users AS
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_guest
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_staff
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_manager
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_owner");
            $usersType = 'VIEW';
        }

        $pdo->exec("INSERT IGNORE INTO user_id_sequence (user_id, email)
            SELECT user_id, email FROM user_guest
            UNION SELECT user_id, email FROM user_staff
            UNION SELECT user_id, email FROM user_manager
            UNION SELECT user_id, email FROM user_owner");
        if ($usersType === 'BASE TABLE') {
            $pdo->exec("CREATE VIEW users AS
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_guest
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_staff
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_manager
                UNION ALL
                SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
                       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
                       last_name, suffix, password_vault, password_hash, status FROM user_owner");
        }
    }
    }

    ensureRoleUserTables($pdo);

    $alterStatements = [
        "ALTER TABLE rooms ADD COLUMN housekeeping_status ENUM('VD','VD_IN_PROGRESS','VC','VR','OOS','OOO') NOT NULL DEFAULT 'VR'",
        "ALTER TABLE rooms ADD COLUMN housekeeping_notes VARCHAR(255) NULL",
        "ALTER TABLE rooms ADD COLUMN housekeeping_updated_at DATETIME NULL",
        "ALTER TABLE bookings ADD COLUMN booking_source ENUM('online','walk_in') NOT NULL DEFAULT 'online'",
        "ALTER TABLE bookings ADD COLUMN inspection_status ENUM('not_inspected','cleared','damage_reported') NOT NULL DEFAULT 'not_inspected'",
        "ALTER TABLE bookings ADD COLUMN inspection_notes TEXT NULL",
        "ALTER TABLE bookings ADD COLUMN inspected_by INT NULL",
        "ALTER TABLE bookings ADD COLUMN inspected_at DATETIME NULL",
        "ALTER TABLE bookings ADD COLUMN damage_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE bookings ADD COLUMN smoking_fine DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE bookings ADD COLUMN policy_violated VARCHAR(120) NULL",
        "ALTER TABLE bookings ADD COLUMN damage_proof_path VARCHAR(255) NULL",
        "ALTER TABLE bookings ADD COLUMN checked_in_at DATETIME NULL",
        "ALTER TABLE bookings ADD COLUMN checked_out_at DATETIME NULL",
        "ALTER TABLE bookings ADD COLUMN cancelled_at DATETIME NULL",
        "ALTER TABLE bookings ADD COLUMN cancel_reason VARCHAR(255) NULL",
        "ALTER TABLE bookings ADD COLUMN refund_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE bookings ADD COLUMN refund_status ENUM('none','eligible_full','partial','non_refundable','refunded') NOT NULL DEFAULT 'none'",
        "ALTER TABLE bookings ADD COLUMN extra_pax_count INT NOT NULL DEFAULT 0",
        "ALTER TABLE bookings ADD COLUMN extra_pax_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE bookings ADD COLUMN fine_payment_ref_no VARCHAR(50) NULL",
        "ALTER TABLE bookings ADD COLUMN fine_payment_proof_path VARCHAR(255) NULL",
        "ALTER TABLE bookings ADD COLUMN fine_settled TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE bookings ADD COLUMN fine_paid_at DATETIME NULL"
    ];

    foreach ($alterStatements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $ignore) {
            // Column already exists — safely continue to next column
        }
    }

} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}