<?php
/**
 * API de synchronisation des données BRVM
 * Endpoint: api_brvm_sync.php
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    exit(0);
}

require_once 'class/DbConnect.php';
require_once 'class/DynamiqueCrud.php';
require_once 'class/BRVMScraperFixed.php';

class BRVMSyncAPI {
    private $crud;
    private $scraper;
    private $logId;

    public function __construct() {
        $this->crud = new DynamiqueCrud();
        $this->scraper = new BRVMScraperFixed();
    }

    /**
     * Point d'entrée principal
     */
    public function handleRequest() {
        $input = json_decode(file_get_contents('php://input'), true);
        $action = $input['action'] ?? $_GET['action'] ?? '';

        try {
            switch ($action) {
                case 'sync_now':
                    return $this->syncNow($input);
                    
                case 'sync_status':
                    return $this->getSyncStatus($input);
                    
                case 'sync_history':
                    return $this->getSyncHistory($input);
                    
                case 'check_market_status':
                    return $this->checkMarketStatus();
                    
                default:
                    throw new Exception("Action non reconnue: $action");
            }
        } catch (Exception $e) {
            http_response_code(500);
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ];
        }
    }

    /**
     * Synchronise immédiatement les données
     */
    private function syncNow($input) {
        $startTime = microtime(true);
        
        // Créer un log de synchronisation
        $this->logId = $this->crud->persist('sync_logs', [
            'sync_type' => 'quotes',
            'sync_status' => 'started',
            'started_at' => date('Y-m-d H:i:s')
        ]);

        try {
            // Récupérer les données du scraper
            $scrapedData = $this->scraper->scrapeData();
            
            if (!$scrapedData || empty($scrapedData)) {
                throw new Exception("Aucune donnée récupérée du site BRVM");
            }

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
                        $stats['errors'][] = "Impossible de créer/trouver l'entreprise: " . $row['Symbole'];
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
                            $stats['errors'][] = "Échec mise à jour: " . $row['Symbole'];
                        }
                    } else {
                        // Insertion
                        $result = $this->crud->persist('stock_quotes', $quoteData);
                        
                        if ($result) {
                            $stats['inserted']++;
                        } else {
                            $stats['failed']++;
                            $stats['errors'][] = "Échec insertion: " . $row['Symbole'];
                        }
                    }

                } catch (Exception $e) {
                    $stats['failed']++;
                    $stats['errors'][] = "Erreur " . $row['Symbole'] . ": " . $e->getMessage();
                }
            }

            $endTime = microtime(true);
            $executionTime = round($endTime - $startTime, 2);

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

            return [
                'success' => true,
                'message' => 'Synchronisation terminée',
                'stats' => $stats,
                'execution_time' => $executionTime,
                'sync_log_id' => $this->logId
            ];

        } catch (Exception $e) {
            // Mettre à jour le log en cas d'erreur fatale
            if ($this->logId) {
                $this->crud->merge('sync_logs', [
                    'sync_status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'completed_at' => date('Y-m-d H:i:s')
                ], [
                    'id' => $this->logId
                ]);
            }

            throw $e;
        }
    }

    /**
     * S'assure que l'entreprise existe dans la base
     */
    private function ensureCompanyExists($row) {
        $symbol = trim($row['Symbole'] ?? '');
        
        if (empty($symbol)) {
            return false;
        }

        // Vérifier si l'entreprise existe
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

        // Tenter de détecter le pays à partir du nom
        $countryId = $this->detectCountry($companyData['name']);
        if ($countryId) {
            $companyData['country_id'] = $countryId;
        }

        return $this->crud->persist('companies', $companyData);
    }

    /**
     * Détecte le pays à partir du nom de l'entreprise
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

        // Calculer la variation en valeur
        $variationValue = $closePrice - $previousClose;

        // Calculer le chiffre d'affaires (turnover)
        $turnover = $volume * $closePrice;

        return [
            'company_id' => $companyId,
            'trading_date' => $tradingDate,
            'open_price' => $openPrice,
            'close_price' => $closePrice,
            'high_price' => max($openPrice, $closePrice), // À améliorer si on a les données
            'low_price' => min($openPrice, $closePrice),  // À améliorer si on a les données
            'previous_close' => $previousClose,
            'volume' => $volume,
            'variation_percent' => $variationPercent,
            'variation_value' => $variationValue,
            'turnover' => $turnover
        ];
    }

    /**
     * Parse un nombre depuis différents formats
     */
    private function parseNumber($value) {
        if (is_numeric($value)) {
            return (float) $value;
        }
        
        // Retirer les espaces et remplacer les virgules
        $cleaned = str_replace([' ', ','], ['', '.'], trim($value));
        
        return is_numeric($cleaned) ? (float) $cleaned : 0;
    }

    /**
     * Récupère le statut de la dernière synchronisation
     */
    private function getSyncStatus($input) {
        $lastSync = $this->crud->findAll('sync_logs', 'id', 'DESC', 1);
        
        if (empty($lastSync)) {
            return [
                'success' => true,
                'message' => 'Aucune synchronisation effectuée',
                'last_sync' => null
            ];
        }

        return [
            'success' => true,
            'last_sync' => $lastSync[0]
        ];
    }

    /**
     * Récupère l'historique des synchronisations
     */
    private function getSyncHistory($input) {
        $page = (int)($input['page'] ?? 1);
        $perPage = (int)($input['per_page'] ?? 20);
        
        $where = [];
        
        if (!empty($input['sync_type'])) {
            $where['sync_type'] = $input['sync_type'];
        }
        
        if (!empty($input['sync_status'])) {
            $where['sync_status'] = $input['sync_status'];
        }

        $result = $this->crud->paginate(
            'sync_logs',
            $page,
            $perPage,
            $where,
            ['started_at' => 'DESC']
        );

        return [
            'success' => true,
            'data' => $result['data'],
            'meta' => $result['meta']
        ];
    }

    /**
     * Vérifie si le marché est ouvert
     */
    private function checkMarketStatus() {
        // Récupérer la configuration
        $config = $this->getSystemConfig();
        
        $timezone = new DateTimeZone($config['timezone'] ?? 'Africa/Abidjan');
        $now = new DateTime('now', $timezone);
        
        $currentTime = $now->format('H:i');
        $currentDay = strtolower($now->format('l'));
        
        $tradingDays = explode(',', $config['trading_days'] ?? 'monday,tuesday,wednesday,thursday,friday');
        
        $isOpenTime = ($currentTime >= $config['market_open_time'] && 
                      $currentTime <= $config['market_close_time']);
        
        $isTradingDay = in_array($currentDay, $tradingDays);
        
        $isOpen = $isOpenTime && $isTradingDay;

        return [
            'success' => true,
            'market_status' => [
                'is_open' => $isOpen,
                'current_time' => $currentTime,
                'current_day' => $currentDay,
                'market_open_time' => $config['market_open_time'],
                'market_close_time' => $config['market_close_time'],
                'next_sync' => $this->calculateNextSync($config, $now)
            ]
        ];
    }

    /**
     * Calcule le prochain temps de synchronisation
     */
    private function calculateNextSync($config, $now) {
        $syncInterval = (int)($config['sync_interval_minutes'] ?? 5);
        $nextSync = clone $now;
        $nextSync->modify("+{$syncInterval} minutes");
        
        return $nextSync->format('Y-m-d H:i:s');
    }

    /**
     * Récupère la configuration système
     */
    private function getSystemConfig() {
        $configs = $this->crud->findAll('system_config');
        $result = [];
        
        foreach ($configs as $config) {
            $result[$config['config_key']] = $config['config_value'];
        }
        
        return $result;
    }
}

// Exécution
$api = new BRVMSyncAPI();
$response = $api->handleRequest();
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);