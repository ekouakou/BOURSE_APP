<?php
class DbConnect {
    protected $pdo;
    private $host = 'localhost';
    private $dbname = 'brvm_trading_app'; // Remplacez par le nom de votre base de données
    private $username = 'root';   // Remplacez par votre nom d'utilisateur
    private $password = 'root';       // Remplacez par votre mot de passe
    private $charset = 'utf8mb4';

    // EN LIGNE
    /*private $host = 'localhost';
    private $dbname = 'brimmobi_quizapp'; // Remplacez par le nom de votre base de données
    private $username = 'brimmobi_quizapp';   // Remplacez par votre nom d'utilisateur
    private $password = 'brimmobi_quizapp';       // Remplacez par votre mot de passe
    private $charset = 'utf8mb4';*/

    
    
    public function __construct() {
        $this->connect();
    }
    
    private function connect() {
        try {
            $dsn = "mysql:host={$this->host};dbname={$this->dbname};charset={$this->charset}";
            
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$this->charset}",
            ];
            
            $this->pdo = new PDO($dsn, $this->username, $this->password, $options);
            
        } catch (PDOException $e) {
            // En production, loguer l'erreur au lieu de l'afficher
            throw new PDOException("Erreur de connexion à la base de données: " . $e->getMessage());
        }
    }
    
    public function getPdo() {
        return $this->pdo;
    }
    
    public function getConnection() {
        return $this->pdo;
    }
}
?>