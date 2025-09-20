<?php
/**
 * Fixed M-Pesa Integration Configuration and Functions
 * Ultra Harvest Global - M-Pesa STK Push Integration
 */

require_once 'database.php';

class MpesaIntegration {
    private $consumer_key;
    private $consumer_secret;
    private $business_shortcode;
    private $passkey;
    private $environment;
    private $callback_url;
    private $base_url;
    
    public function __construct() {
        // Get M-Pesa settings from database
        $this->consumer_key = getSystemSetting('mpesa_consumer_key', '');
        $this->consumer_secret = getSystemSetting('mpesa_consumer_secret', '');
        $this->business_shortcode = getSystemSetting('mpesa_shortcode', '');
        $this->passkey = getSystemSetting('mpesa_passkey', '');
        $this->environment = getSystemSetting('mpesa_environment', 'sandbox');
        
        // Set URLs based on environment
        $this->base_url = $this->environment === 'live' ? 
            'https://api.safaricom.co.ke' : 
            'https://sandbox.safaricom.co.ke';
            
        $this->callback_url = SITE_URL . 'api/mpesa-callback.php';
        
        // Create logs directory if it doesn't exist
        $log_dir = dirname(__DIR__) . '/logs';
        if (!is_dir($log_dir)) {
            mkdir($log_dir, 0755, true);
        }
    }
    
    /**
     * Get access token from M-Pesa API
     */
    private function getAccessToken() {
        $url = $this->base_url . '/oauth/v1/generate?grant_type=client_credentials';
        $credentials = base64_encode($this->consumer_key . ':' . $this->consumer_secret);
        
        $headers = [
            'Authorization: Basic ' . $credentials,
            'Content-Type: application/json'
        ];
        
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Ultra Harvest M-Pesa Integration'
        ]);
        
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        
        // Log the request for debugging
        $this->logRequest('GET_TOKEN', $url, [], $response, $httpCode);
        
        if ($error) {
            $this->logError("CURL Error: $error");
            return null;
        }
        
        if ($httpCode === 200 && $response) {
            $result = json_decode($response, true);
            if (isset($result['access_token'])) {
                return $result['access_token'];
            }
        }
        
        $this->logError("Failed to get access token. HTTP Code: $httpCode, Response: $response");
        return null;
    }
    
    /**
     * Generate password for STK push
     */
    private function generatePassword() {
        $timestamp = date('YmdHis');
        $password = base64_encode($this->business_shortcode . $this->passkey . $timestamp);
        return ['password' => $password, 'timestamp' => $timestamp];
    }
    
    /**
     * Initiate STK Push payment
     */
    public function stkPush($phone_number, $amount, $account_reference, $transaction_desc) {
        try {
            // Validate inputs
            if (empty($phone_number) || empty($amount) || $amount <= 0) {
                return ['success' => false, 'message' => 'Invalid phone number or amount'];
            }
            
            $access_token = $this->getAccessToken();
            if (!$access_token) {
                return ['success' => false, 'message' => 'Failed to get M-Pesa access token'];
            }
            
            $url = $this->base_url . '/mpesa/stkpush/v1/processrequest';
            $password_data = $this->generatePassword();
            
            // Format phone number
            $phone_number = $this->formatPhoneNumber($phone_number);
            
            // Prepare request data
            $curl_post_data = [
                'BusinessShortCode' => $this->business_shortcode,
                'Password' => $password_data['password'],
                'Timestamp' => $password_data['timestamp'],
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => (int)$amount, // Ensure it's an integer
                'PartyA' => $phone_number,
                'PartyB' => $this->business_shortcode,
                'PhoneNumber' => $phone_number,
                'CallBackURL' => $this->callback_url,
                'AccountReference' => $account_reference,
                'TransactionDesc' => $transaction_desc
            ];
            
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $access_token
            ];
            
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($curl_post_data),
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'Ultra Harvest M-Pesa Integration'
            ]);
            
            $response = curl_exec($curl);
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            
            // Log the request
            $this->logRequest('STK_PUSH', $url, $curl_post_data, $response, $httpCode);
            
            if ($error) {
                $this->logError("STK Push CURL Error: $error");
                return ['success' => false, 'message' => 'Connection error'];
            }
            
            if ($httpCode === 200 && $response) {
                $result = json_decode($response, true);
                
                if (isset($result['ResponseCode']) && $result['ResponseCode'] === '0') {
                    return [
                        'success' => true,
                        'checkout_request_id' => $result['CheckoutRequestID'],
                        'merchant_request_id' => $result['MerchantRequestID'],
                        'message' => $result['ResponseDescription'] ?? 'Payment request sent successfully'
                    ];
                } else {
                    $error_message = $result['ResponseDescription'] ?? $result['errorMessage'] ?? 'Unknown error';
                    return [
                        'success' => false,
                        'message' => $error_message
                    ];
                }
            }
            
            return ['success' => false, 'message' => "HTTP Error: $httpCode"];
            
        } catch (Exception $e) {
            $this->logError("STK Push Exception: " . $e->getMessage());
            return ['success' => false, 'message' => 'Payment system error'];
        }
    }
    
    /**
     * Query STK Push transaction status
     */
    public function queryTransaction($checkout_request_id) {
        try {
            $access_token = $this->getAccessToken();
            if (!$access_token) {
                return ['success' => false, 'message' => 'Failed to get access token'];
            }
            
            $url = $this->base_url . '/mpesa/stkpushquery/v1/query';
            $password_data = $this->generatePassword();
            
            $curl_post_data = [
                'BusinessShortCode' => $this->business_shortcode,
                'Password' => $password_data['password'],
                'Timestamp' => $password_data['timestamp'],
                'CheckoutRequestID' => $checkout_request_id
            ];
            
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $access_token
            ];
            
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($curl_post_data),
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2
            ]);
            
            $response = curl_exec($curl);
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            
            // Log the request
            $this->logRequest('QUERY_TRANSACTION', $url, $curl_post_data, $response, $httpCode);
            
            if ($httpCode === 200 && $response) {
                return json_decode($response, true);
            }
            
            return ['success' => false, 'message' => "Query failed with HTTP code: $httpCode"];
            
        } catch (Exception $e) {
            $this->logError("Query Transaction Exception: " . $e->getMessage());
            return ['success' => false, 'message' => 'Query system error'];
        }
    }
    
    /**
     * Format phone number to M-Pesa standard (254XXXXXXXXX)
     */
    private function formatPhoneNumber($phone) {
        // Remove any non-numeric characters
        $phone = preg_replace('/[^0-9]/', '', $phone);
        
        // Handle different formats
        if (strlen($phone) == 10 && substr($phone, 0, 1) === '0') {
            // 0712345678 -> 254712345678
            $phone = '254' . substr($phone, 1);
        } elseif (strlen($phone) == 9 && (substr($phone, 0, 1) === '7' || substr($phone, 0, 1) === '1')) {
            // 712345678 -> 254712345678
            $phone = '254' . $phone;
        } elseif (strlen($phone) == 12 && substr($phone, 0, 3) === '254') {
            // Already in correct format
            $phone = $phone;
        } elseif (strlen($phone) == 13 && substr($phone, 0, 4) === '+254') {
            // +254712345678 -> 254712345678
            $phone = substr($phone, 1);
        }
        
        // Validate final format
        if (strlen($phone) !== 12 || substr($phone, 0, 3) !== '254') {
            throw new Exception("Invalid phone number format: $phone");
        }
        
        return $phone;
    }
    
    /**
     * Validate M-Pesa configuration
     */
    public function validateConfiguration() {
        $errors = [];
        
        if (empty($this->consumer_key)) {
            $errors[] = 'Consumer Key is required';
        }
        
        if (empty($this->consumer_secret)) {
            $errors[] = 'Consumer Secret is required';
        }
        
        if (empty($this->business_shortcode)) {
            $errors[] = 'Business Shortcode is required';
        }
        
        if (empty($this->passkey)) {
            $errors[] = 'Passkey is required';
        }
        
        if (!in_array($this->environment, ['sandbox', 'live'])) {
            $errors[] = 'Invalid environment specified';
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }
    
    /**
     * Test M-Pesa connection
     */
    public function testConnection() {
        try {
            $validation = $this->validateConfiguration();
            if (!$validation['valid']) {
                return [
                    'success' => false, 
                    'message' => 'Configuration errors: ' . implode(', ', $validation['errors'])
                ];
            }
            
            $token = $this->getAccessToken();
            if ($token) {
                return [
                    'success' => true, 
                    'message' => 'Connection successful. Token obtained.',
                    'environment' => $this->environment
                ];
            } else {
                return [
                    'success' => false, 
                    'message' => 'Failed to obtain access token. Check your credentials.'
                ];
            }
        } catch (Exception $e) {
            $this->logError("Test Connection Exception: " . $e->getMessage());
            return [
                'success' => false, 
                'message' => 'Connection test failed: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Log requests for debugging
     */
    private function logRequest($type, $url, $data, $response, $httpCode) {
        $log_data = [
            'timestamp' => date('Y-m-d H:i:s'),
            'type' => $type,
            'url' => $url,
            'request_data' => $data,
            'response' => $response,
            'http_code' => $httpCode,
            'environment' => $this->environment
        ];
        
        $log_file = dirname(__DIR__) . '/logs/mpesa_requests.log';
        file_put_contents($log_file, json_encode($log_data) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
    
    /**
     * Log errors
     */
    private function logError($message) {
        $log_entry = date('Y-m-d H:i:s') . " - M-Pesa Error: $message" . PHP_EOL;
        error_log($log_entry, 3, dirname(__DIR__) . '/logs/mpesa_errors.log');
    }
}

/**
 * Helper function to initiate M-Pesa payment
 */
function initiateMpesaPayment($phone, $amount, $transaction_id, $description = 'Ultra Harvest Deposit') {
    try {
        $mpesa = new MpesaIntegration();
        
        // Validate configuration first
        $config_validation = $mpesa->validateConfiguration();
        if (!$config_validation['valid']) {
            return [
                'success' => false,
                'message' => 'M-Pesa not configured: ' . implode(', ', $config_validation['errors'])
            ];
        }
        
        // Create account reference
        $account_reference = "UH" . str_pad($transaction_id, 6, '0', STR_PAD_LEFT);
        
        $result = $mpesa->stkPush($phone, $amount, $account_reference, $description);
        
        if ($result['success']) {
            // Store the checkout request ID for later verification
            global $db;
            $stmt = $db->prepare("UPDATE transactions SET mpesa_request_id = ?, phone_number = ? WHERE id = ?");
            $stmt->execute([$result['checkout_request_id'], $phone, $transaction_id]);
            
            // Log the transaction attempt
            error_log("M-Pesa STK Push initiated: Transaction ID $transaction_id, Amount: $amount, Phone: $phone, CheckoutRequestID: {$result['checkout_request_id']}");
        }
        
        return $result;
    } catch (Exception $e) {
        error_log("M-Pesa Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'Payment system temporarily unavailable: ' . $e->getMessage()
        ];
    }
}

/**
 * Validate phone number format
 */
function validatePhoneNumber($phone) {
    // Remove any non-numeric characters
    $phone = preg_replace('/[^0-9]/', '', $phone);
    
    // Check if it's a valid Kenyan phone number
    $patterns = [
        '/^254[17][0-9]{8}$/',  // 254712345678 or 254112345678
        '/^0[17][0-9]{8}$/',    // 0712345678 or 0112345678
        '/^[17][0-9]{8}$/'      // 712345678 or 112345678
    ];
    
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $phone)) {
            return true;
        }
    }
    
    return false;
}

/**
 * Get M-Pesa transaction statement
 */
function getMpesaStatement($start_date, $end_date) {
    // This would implement C2B Register URL and Transaction Status APIs
    // For future implementation when needed
    return [
        'success' => true,
        'transactions' => [],
        'message' => 'Statement retrieval feature coming soon'
    ];
}

/**
 * Register M-Pesa URLs (for C2B)
 */
function registerMpesaUrls() {
    try {
        $mpesa = new MpesaIntegration();
        
        // This would register confirmation and validation URLs
        // Implementation depends on whether you want C2B functionality
        
        return [
            'success' => true,
            'message' => 'URL registration feature available on request'
        ];
    } catch (Exception $e) {
        return [
            'success' => false,
            'message' => 'URL registration failed: ' . $e->getMessage()
        ];
    }
}
?>