<?php
namespace App\Controllers;

use App\Models\SyncLog;
use App\Services\PromotionService;
use App\Services\ProductCacheService;
use App\Services\PromotionFilters;

class ApiController {
    
    public function handleRequest() {
        header('Content-Type: application/json');
        
        $action = $_GET['action'] ?? 'index';
        
        try {
            switch ($action) {
                case 'sync_all':
                    $this->syncAll();
                    break;
                    
                case 'get_logs':
                    $this->getLogs();
                    break;
                    
                case 'get_log_details':
                    $this->getLogDetails();
                    break;
                    
                case 'get_stats':
                    $this->getStats();
                    break;
                    
                case 'test_filters':
                    $this->testFilters();
                    break;
                    
                default:
                    http_response_code(404);
                    echo json_encode(['error' => 'Unknown action']);
            }
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => $e->getMessage()
            ]);
        }
    }
    
    private function syncAll() {
        $promotionService = new PromotionService();
        $result = $promotionService->queueAllPromotions();
        
        echo json_encode([
            'success' => true,
            'result' => $result
        ]);
    }
    
    private function getLogs() {
        $syncLog = new SyncLog();
        $limit = $_GET['limit'] ?? 100;
        
        $logs = $syncLog->findAll($limit);
        echo json_encode($logs);
    }
    
    private function getLogDetails() {
        $id = $_GET['id'] ?? null;
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing log ID']);
            return;
        }
        
        $syncLog = new SyncLog();
        $log = $syncLog->findById($id);
        
        if (!$log) {
            http_response_code(404);
            echo json_encode(['error' => 'Log not found']);
            return;
        }
        
        echo json_encode($log);
    }
    
    private function getStats() {
        $syncLog = new SyncLog();
        $stats = $syncLog->getStats();
        
        echo json_encode($stats);
    }
    
    private function testFilters() {
        try {
            $filters = PromotionFilters::from($_POST['filters'] ?? '{}');
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            return;
        }

        $cache = new ProductCacheService();
        echo json_encode([
            'success' => true,
            'count' => $cache->countProductsByFilters($filters),
            'products' => $cache->getProductsByFilters($filters, 10),
            'filters_used' => $filters->toArray()
        ]);
    }
}
