<?php
/**
 * Kasir Ibtidaiyah - Database Configuration (TEMPLATE)
 * =====================================================
 * INSTRUKSI:
 * 1. Salin file ini menjadi: config/database.php
 * 2. Isi kredensial database Anda
 * 3. JANGAN commit file database.php yang sudah diisi!
 *
 * Untuk LOCAL (XAMPP):
 *   host     = 'localhost'
 *   dbname   = 'sarungsantristore'
 *   username = 'root'
 *   password = ''
 *
 * Untuk cPanel Hosting:
 *   host     = 'localhost'
 *   dbname   = 'username_namadb'
 *   username = 'username_userdb'
 *   password = 'password_db_anda'
 */

class Database {
    private static $instance = null;
    private $pdo;

    // ▼▼▼ ISI KREDENSIAL DATABASE ANDA DI SINI ▼▼▼
    private $host = 'localhost';
    private $dbname = 'sarungsantristore';   // Ganti sesuai database Anda
    private $username = 'root';              // Ganti sesuai user database
    private $password = '';                  // Ganti sesuai password database
    private $charset = 'utf8mb4';

    private function __construct() {
        try {
            $dsn = "mysql:host={$this->host};dbname={$this->dbname};charset={$this->charset}";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$this->charset}",
            ];
            $this->pdo = new PDO($dsn, $this->username, $this->password, $options);
        } catch (PDOException $e) {
            die('<div style="font-family:sans-serif;padding:40px;text-align:center;">
                <h2 style="color:#dc3545;">Koneksi Database Gagal</h2>
                <p>Pastikan MySQL sudah berjalan dan database <strong>' . $this->dbname . '</strong> sudah dibuat.</p>
                <p style="color:#666;font-size:13px;">Error: ' . $e->getMessage() . '</p>
            </div>');
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->pdo;
    }

    public static function conn() {
        return self::getInstance()->getConnection();
    }

    private function __clone() {}
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}

