<?php
/**
 * Script CRON pour synchronisation automatique BRVM
 * Fichier: cron_sync_brvm.php
 * 
 * Configuration crontab recommandée:
 * 
 * # Pendant les heures de marché (8:30 - 16:00), toutes les 5 minutes du lundi au vendredi
 * */5 8-16 * * 1-5 /usr/bin/php /path/to/cron_sync_brvm.php >> /path/to/logs/sync.log 2>&1
 * 
 * # Alternative: toutes les 10 minutes
 * */10 8-16 * * 1-5 /usr/bin/php /path/to/cron_sync_brvm.php >> /path/to/logs/sync.log 2>&1
 */

// Configuration
define('SCRIPT_START_TIME', microtime(true));
define('LOG_FILE', __DIR__ . '/logs/sync_cron.log');
define('LOCK_FILE', __DIR__ . '/locks/sync.lock');
define('MAX_EXECUTION_TIME', 300); // 5 minutes

// Créer les répertoires si nécessaire
@mkdir(dirname(LOG_FILE), 0755, true);
@mkdir(dirname(LOCK_FILE), 0755, true);

// Classes nécessaires
require_once __DIR__ . '/DbConnect.php';
require_once __DIR__ . '/DynamiqueCrud.php';
require_once __DIR__ . '/BRVMScraperFixed.php';

class BRVMCronSync {
    private $crud;
    private $scraper;
    private $logId;
    private $config;

    public function __construct() {
        $this->crud = new DynamiqueCrud();
        $this->scraper = new BRVMScraperFixed();
        $this->loadConfig();
    }

    /**
     * Charge la configuration système
     */
    private function loadConfig() {
        $configs = $this->crud->findAll('system_config');
        $this->config = [];
        
        foreach ($configs as $config) {
            $this->config[$config['config_key']] = $config['config_value'];
        }
    }

    /**
     * Vérifie si le marché est ouvert
     */
    private function isMarketOpen() {
        $timezone = new DateTimeZone($this->config['timezone'] ?? 'Africa/Abidjan');
        $now = new DateTime('now', $timezone);
        
        $currentTime = $now->format('H:i');
        $currentDay = strtolower($now->format('l'));
        
        $tradingDays = explode(',', $this->config['trading_days'] ?? 'monday,tuesday,wednesday,thursday,friday');
        
        $marketOpen = $this->config['market_open_time'] ?? '08:30';
        $marketClose = $this->config['market_close_time'] ?? '16:00';
        
        $isOpenTime = ($currentTime >= $marketOpen && $currentTime <= $marketClose);
        $isTradingDay = in_array($currentDay, $tradingDays);
        
        return $isOpenTime && $isTradingDay;
    }

    /**
     * Vérifie si une synchronisation est déjà en cours
     */
    private function isLocked() {
        if (file_exists(LOCK_FILE)) {
            $lockTime = filemtime(LOCK_FILE);
            // Si le lock a plus de 10 minutes, on considère qu'il est obsolète
            if (time() - $lockTime > 600) {
                $this->log("Lock obsolète détecté, suppression");
                unlink(LOCK_FILE);
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Crée un fichier lock
     */
    private function createLock() {
        file_put_contents(LOCK_FILE, getmypid());
    }

    /**
     * Supprime le fichier lock
     */
    private function removeLock() {
        if (file_exists(LOCK_FILE)) {
            unlink(LOCK_FILE);
        }
    }

    /**
     * Logging
     */
    private function log($message, $level = 'INFO') {
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[$timestamp][$level] $message" . PHP_EOL;
        
        // Log dans le fichier
        file_put_contents(LOG_FILE, $logMessage, FILE_APPEND);
        
        // Afficher aussi dans la console
        echo $logMessage;
    }

    /**
     * Exécute la synchronisation
     */
    public function run() {
        $this->log("========== DÉBUT SYNCHRONISATION CRON ==========");
        
        try {
            // Vérifier si une synchro est déjà en cours
            if ($this->isLocked()) {
                $this->log("Une synchronisation est déjà en cours, abandon", "WARNING");
                return false;
            }

            // Vérifier si le marché est ouvert
            if (!$this->isMarketOpen()) {
                $this->log("Marché fermé, pas de synchronisation nécessaire", "INFO");
                return false;
            }

            // Créer le lock
            $this->createLock();
            $this->log("Lock créé");

            // Créer un log de synchronisation
            $this->logId = $this->crud->persist('sync_logs', [
                'sync_type' => 'quotes',
                'sync_status' => 'started',
                'started_at' => date('Y-m-d H:i:s')
            ]);

            $this->log("Log de synchro créé avec ID: {$this->logId}");

            // Récupérer les données
            $this->log("Récupération des données depuis BRVM...");
            $scrapedData = $this->scraper->scrapeData();
            
            if (!$scrapedData || empty($scrapedData)) {
                throw new Exception("Aucune donnée récupérée du site BRVM");
            }

            $this->log("Données récupérées: " . count($scrapedData) . " enregistrements");

            // Traiter les données
            $stats = $this->processData($scrapedData);

            // Calculer le temps d'exécution
            $executionTime = round(microtime(true) - SCRIPT_START_TIME, 2);
            $this->log("Temps d'exécution: {$executionTime}s");

            // Mettre à jour le log
            $this->crud->merge('sync_logs', [
                'sync_status' => ($stats['failed'] > 0) ? 'partial' : 'success',
                'records_processed' => $stats['processed'],
                'records_inserted' => $stats['inserted'],
                'records_updated' => $stats['updated'],
                'records_failed' => $stats['failed'],
                'error_message' => !empty($stats['errors']) ? json_encode($stats['errors']) : null,
                'completed_at' => date('Y-m-d H:i:s'),
                'execution_time' => $executionTime
            ], [
                'id' => $this->logId
            ]);

            $this->log("Statistiques: Traités={$stats['processed']}, Insérés={$stats['inserted']}, Mis à jour={$stats['updated']}, Échoués={$stats['failed']}");
            
            // Nettoyer les anciennes données si configuré
            $this->cleanOldData();

            $this->log("========== SYNCHRONISATION TERMINÉE AVEC SUCCÈS ==========");
            
            return true;

        } catch (Exception $e) {
            $this->log("ERREUR: " . $e->getMessage(), "ERROR");
            $this->log("Trace: " . $e->getTraceAsString(), "ERROR");
            
            // Mettre à jour le log en cas d'erreur
            if ($this->logId) {
                $this->crud->merge('sync_logs', [
                    'sync_status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'completed_at' => date('Y-m-d H:i:s')
                ], [
                    'id' => $this->logId
                ]);
            }
            
            return false;
            
        } finally {
            // Toujours supprimer le lock
            $this->removeLock();
            $this->log("Lock supprimé");
        }
    }

    /**
     * Traite les données récupérées
     */
    private function processData($scrapedData) {
        $stats = [
            'processed' => 0,
            'inserted' => 0,
            'updated' => 0,
            'failed' => 0,
            'errors' => []
        ];

        $today = date('Y-m-d');

        foreach ($scrapedData as $row) {
            $stats['processed']++;
            
            try {
                // Vérifier/créer l'entreprise
                $companyId = $this->ensureCompanyExists($row);
                
                if (!$companyId) {
                    $stats['failed']++;
                    $stats['errors'][] = "Impossible de créer/trouver l'entreprise: " . ($row['Symbole'] ?? 'UNKNOWN');
                    continue;
                }

                // Préparer les données de cotation
                $quoteData = $this->prepareQuoteData($row, $companyId, $today);
                
                // Vérifier si la cotation existe déjà
                $existing = $this->crud->find('stock_quotes', [
                    'company_id' => $companyId,
                    'trading_date' => $today
                ]);

                if (!empty($existing)) {
                    // Mise à jour
                    $result = $this->crud->merge(
                        'stock_quotes',
                        $quoteData,
                        [
                            'company_id' => $companyId,
                            'trading_date' => $today
                        ]
                    );
                    
                    if ($result !== false) {
                        $stats['updated']++;
                    } else {
                        $stats['failed']++;
                    }
                } else {
                    // Insertion
                    $result = $this->crud->persist('stock_quotes', $quoteData);
                    
                    if ($result) {
                        $stats['inserted']++;
                    } else {
                        $stats['failed']++;
                    }
                }

            } catch (Exception $e) {
                $stats['failed']++;
                $stats['errors'][] = ($row['Symbole'] ?? 'UNKNOWN') . ": " . $e->getMessage();
                $this->log("Erreur traitement " . ($row['Symbole'] ?? 'UNKNOWN') . ": " . $e->getMessage(), "ERROR");
            }
        }

        return $stats;
    }

    /**
     * S'assure que l'entreprise existe
     */
    private function ensureCompanyExists($row) {
        $symbol = trim($row['Symbole'] ?? '');
        
        if (empty($symbol)) {
            return false;
        }

        $existing = $this->crud->find('companies', ['symbol' => $symbol]);
        
        if (!empty($existing)) {
            return $existing[0]['id'];
        }

        // Créer l'entreprise
        $companyData = [
            'symbol' => $symbol,
            'name' => trim($row['Nom'] ?? $symbol),
            'full_name' => trim($row['Nom'] ?? $symbol),
            'active' => 1
        ];

        // Détecter le pays
        $countryId = $this->detectCountry($companyData['name']);
        if ($countryId) {
            $companyData['country_id'] = $countryId;
        }

        return $this->crud->persist('companies', $companyData);
    }

    /**
     * Détecte le pays à partir du nom
     */
    private function detectCountry($companyName) {
        $countryPatterns = [
            'COTE D\'IVOIRE' => 'CI',
            'SENEGAL' => 'SN',
            'BURKINA FASO' => 'BF',
            'BENIN' => 'BJ',
            'TOGO' => 'TG',
            'NIGER' => 'NE',
            'MALI' => 'ML'
        ];

        $upperName = strtoupper($companyName);
        
        foreach ($countryPatterns as $pattern => $code) {
            if (strpos($upperName, $pattern) !== false) {
                $country = $this->crud->find('countries', ['code' => $code]);
                return !empty($country) ? $country[0]['id'] : null;
            }
        }

        return null;
    }

    /**
     * Prépare les données de cotation
     */
    private function prepareQuoteData($row, $companyId, $tradingDate) {
        $openPrice = $this->parseNumber($row['Cours Ouverture (FCFA)'] ?? 0);
        $closePrice = $this->parseNumber($row['Cours Clôture (FCFA)'] ?? 0);
        $previousClose = $this->parseNumber($row['Cours veille (FCFA)'] ?? 0);
        $volume = $this->parseNumber($row['Volume'] ?? 0);
        $variationPercent = $this->parseNumber($row['Variation (%)'] ?? 0);

        $variationValue = $closePrice - $previousClose;
        $turnover = $volume * $closePrice;

        return [
            'company_id' => $companyId,
            'trading_date' => $tradingDate,
            'open_price' => $openPrice,
            'close_price' => $closePrice,
            'high_price' => max($openPrice, $closePrice),
            'low_price' => min($openPrice, $closePrice),
            'previous_close' => $previousClose,
            'volume' => $volume,
            'variation_percent' => $variationPercent,
            'variation_value' => $variationValue,
            'turnover' => $turnover
        ];
    }

    /**
     * Parse un nombre
     */
    private function parseNumber($value) {
        if (is_numeric($value)) {
            return (float) $value;
        }
        
        $cleaned = str_replace([' ', ','], ['', '.'], trim($value));
        return is_numeric($cleaned) ? (float) $cleaned : 0;
    }

    /**
     * Nettoie les anciennes données
     */
    private function cleanOldData() {
        $retentionDays = (int)($this->config['data_retention_days'] ?? 730);
        
        if ($retentionDays <= 0) {
            return; // Pas de nettoyage
        }

        $cutoffDate = date('Y-m-d', strtotime("-{$retentionDays} days"));
        
        $this->log("Nettoyage des données antérieures à $cutoffDate");

        // Supprimer les anciennes cotations
        $sql = "DELETE FROM stock_quotes WHERE trading_date < ?";
        $result = $this->crud->executeCustomQuery($sql, [$cutoffDate]);
        
        $this->log("Anciennes cotations supprimées");

        // Nettoyer les logs de synchro de plus de 90 jours
        $logCutoff = date('Y-m-d', strtotime('-90 days'));
        $sql = "DELETE FROM sync_logs WHERE started_at < ?";
        $this->crud->executeCustomQuery($sql, [$logCutoff]);
        
        $this->log("Anciens logs supprimés");
    }
}

// Exécution du script
$sync = new BRVMCronSync();
$success = $sync->run();

exit($success ? 0 : 1);