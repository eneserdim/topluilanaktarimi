<?php
/**
 * Plugin Name: Bulk Property Importer for Houzez
 * Plugin URI: 
 * Description: JSON dosyalarından toplu ilan aktarımı yapar. Houzez teması ile uyumludur.
 * Version: 1.0.0
 * Author: Your Name
 * Text Domain: bulk-property-importer
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class BulkPropertyImporter {
    
    private $current_images_count = 0;
    private $current_skipped_images = 0;
    private $current_updated = false; // Güncellenen ilan sayacı
    private $debug_image_ids = array();
    private $import_history = array();
    private $error_log_file;
    private $start_time;
    private $memory_peak;
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        
        // AJAX handler'ları ekle
        add_action('wp_ajax_bulk_property_import', array($this, 'ajax_bulk_property_import'));
        add_action('wp_ajax_bulk_property_upload', array($this, 'ajax_bulk_property_upload'));
        add_action('wp_ajax_get_import_history', array($this, 'ajax_get_import_history'));
        add_action('wp_ajax_retry_failed_import', array($this, 'ajax_retry_failed_import'));
        add_action('wp_ajax_get_error_log', array($this, 'ajax_get_error_log'));
        
        // AJAX URL ve nonce'u script'e aktar
        add_action('wp_ajax_get_import_settings', array($this, 'ajax_get_import_settings'));
        
        // Error log dosyasını ayarla
        $this->error_log_file = WP_CONTENT_DIR . '/logs/bulk-property-importer-errors.log';
        $this->ensure_log_directory();
        
        // Import başlangıç zamanını kaydet
        $this->start_time = microtime(true);
    }
    
    /**
     * Ensure log directory exists
     */
    private function ensure_log_directory() {
        $log_dir = WP_CONTENT_DIR . '/logs';
        if (!file_exists($log_dir)) {
            wp_mkdir_p($log_dir);
        }
        
        // .htaccess ile log dosyalarını koru
        $htaccess_file = $log_dir . '/.htaccess';
        if (!file_exists($htaccess_file)) {
            file_put_contents($htaccess_file, "Order deny,allow\nDeny from all");
        }
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_submenu_page(
            'edit.php?post_type=property',
            'Toplu İlan Aktarımı',
            'Toplu Aktarım',
            'manage_options',
            'bulk-property-importer',
            array($this, 'admin_page')
        );
    }
    
    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'property_page_bulk-property-importer') {
            return;
        }
        
        wp_enqueue_style('wp-admin');
        wp_enqueue_script('jquery');
        
        // AJAX için gerekli script'leri ekle
        wp_enqueue_script('bulk-property-importer-ajax', plugin_dir_url(__FILE__) . 'js/ajax-handler.js', array('jquery'), '1.0.0', true);
        
        // Debug için script URL'ini log'la
        error_log('AJAX Script URL: ' . plugin_dir_url(__FILE__) . 'js/ajax-handler.js');
        
        // AJAX URL ve nonce'u script'e aktar
        wp_localize_script('bulk-property-importer-ajax', 'bulk_importer_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('bulk_property_importer_nonce'),
            'strings' => array(
                'importing' => 'İlanlar aktarılıyor...',
                'success' => 'İşlem başarıyla tamamlandı!',
                'error' => 'Hata oluştu!'
            )
        ));
    }
    
    /**
     * Admin page content
     */
    public function admin_page() {
        // Process form submission (fallback için)
        if (isset($_POST['import_properties']) && isset($_FILES['json_file'])) {
            $this->process_import();
        }
        
        $this->display_admin_page();
    }
    
    /**
     * AJAX handler for bulk property import
     */
    public function ajax_bulk_property_import() {
        // Debug için log ekle
        error_log('AJAX Request received: ' . print_r($_POST, true));
        
        // Nonce kontrolü
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            error_log('Nonce verification failed');
            wp_send_json_error('Güvenlik hatası!');
        }
        
        // JSON verisi kontrolü
        if (!isset($_POST['json_data'])) {
            error_log('JSON data not found in POST');
            wp_send_json_error('JSON verisi bulunamadı!');
        }
        
        $json_data = json_decode(stripslashes($_POST['json_data']), true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('JSON decode error: ' . json_last_error_msg());
            wp_send_json_error('Geçersiz JSON formatı!');
        }
        
        // Update existing seçeneğini al
        $update_existing = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';
        
        // Import işlemini başlat
        $result = $this->process_ajax_import($json_data, $update_existing);
        wp_send_json_success($result);
    }
    
    /**
     * AJAX handler for file upload
     */
    public function ajax_bulk_property_upload() {
        // Debug için log ekle
        error_log('AJAX File Upload Request received: ' . print_r($_POST, true));
        error_log('FILES: ' . print_r($_FILES, true));
        
        // Nonce kontrolü
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            error_log('File upload nonce verification failed');
            wp_send_json_error('Güvenlik hatası!');
        }
        
        // File upload kontrolü
        if (!isset($_FILES['json_file'])) {
            error_log('JSON file not found in FILES');
            wp_send_json_error('Dosya bulunamadı!');
        }
        
        $json_file = $_FILES['json_file'];
        
        if ($json_file['error'] !== UPLOAD_ERR_OK) {
            error_log('File upload error: ' . $json_file['error']);
            wp_send_json_error('Dosya yükleme hatası!');
        }
        
        $json_content = file_get_contents($json_file['tmp_name']);
        $json_data = json_decode($json_content, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('JSON decode error: ' . json_last_error_msg());
            wp_send_json_error('Geçersiz JSON formatı!');
        }
        
        // Update existing seçeneğini al
        $update_existing = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';
        
        // Import işlemini başlat
        $result = $this->process_ajax_import($json_data, $update_existing);
        wp_send_json_success($result);
    }
    
    /**
     * Process import for AJAX requests
     */
    private function process_ajax_import($properties_data, $update_existing = false) {
        if (!isset($properties_data['İlan Listesi'])) {
            return array('error' => 'JSON dosyasında İlan Listesi bulunamadı!');
        }
        
        // Memory ve timeout optimizasyonu
        $this->optimize_for_large_imports();
        
        $imported_count = 0;
        $skipped_count = 0;
        $updated_count = 0; // Güncellenen ilan sayısı
        $total_images = 0;
        $skipped_images = 0;
        $errors = array();
        
        $total_properties = count($properties_data['İlan Listesi']);
        $current_property = 0;
        
        // Batch processing için ayarlar
        $batch_size = 20; // Her batch'te 20 ilan işle
        $total_batches = ceil($total_properties / $batch_size);
        
        for ($batch = 0; $batch < $total_batches; $batch++) {
            $start_index = $batch * $batch_size;
            $end_index = min(($batch + 1) * $batch_size, $total_properties);
            $batch_properties = array_slice($properties_data['İlan Listesi'], $start_index, $end_index - $start_index);
            
            foreach ($batch_properties as $property) {
                $current_property++;
                
                // Her 5 ilanda bir memory temizliği (daha sık)
                if ($current_property % 5 === 0) {
                    $this->cleanup_memory();
                }
                
                // Progress bilgisi güncelle
                $progress = round(($current_property / $total_properties) * 100);
                $this->update_ajax_progress($progress, "İlan $current_property/$total_properties işleniyor... (Batch " . ($batch + 1) . "/$total_batches)");
                
                $result = $this->create_property_from_json($property, $update_existing);
                if ($result['success']) {
                    $imported_count++;
                    if (isset($result['images_count'])) {
                        $total_images += $result['images_count'];
                    }
                    if (isset($result['skipped_images'])) {
                        $skipped_images += $result['skipped_images'];
                    }
                    // Güncellenen ilan sayısını kontrol et
                    if (isset($result['updated']) && $result['updated']) {
                        $updated_count++;
                    }
                } elseif (isset($result['skipped']) && $result['skipped']) {
                    $skipped_count++;
                } else {
                    $errors[] = $result['error'];
                }
            }
            
            // Her batch sonrası memory temizliği
            $this->cleanup_memory();
            
            // Batch arası kısa bekleme (server yükünü azalt)
            if ($batch < $total_batches - 1) {
                usleep(100000); // 0.1 saniye bekle
            }
        }
        
        $message = "İşlem tamamlandı! $imported_count ilan başarıyla aktarıldı.";
        if ($updated_count > 0) {
            $message .= " $updated_count ilan güncellendi (silinip yeniden oluşturuldu).";
        }
        if ($skipped_count > 0) {
            $message .= " $skipped_count ilan zaten mevcut olduğu için atlandı.";
        }
        if ($total_images > 0) {
            $message .= " Toplam $total_images görsel yüklendi.";
        }
        if ($skipped_images > 0) {
            $message .= " $skipped_images görsel bulunamadığı için atlandı.";
        }
        if (!empty($errors)) {
            $message .= " Hatalar: " . implode(', ', $errors);
        }
        
        // Önemli not ekle
        if ($imported_count > 0) {
            $message .= "<br><br><strong>⚠️ Önemli Not:</strong><br>";
            $message .= "• Galeri görselleri için post düzenleme sayfasında 'Güncelle' butonuna tıklayın<br>";
            $message .= "• Bu Meta Box plugin'inin galeriyi doğru şekilde yüklemesi için gerekli";
        }
        
        // Performance log'u ekle
        $this->log_performance('Bulk Import', array(
            'total_properties' => $total_properties,
            'imported_count' => $imported_count,
            'skipped_count' => $skipped_count,
            'total_images' => $total_images,
            'skipped_images' => $skipped_images,
            'errors_count' => count($errors)
        ));
        
        // Import history'e ekle
        $this->save_import_history(array(
            'timestamp' => current_time('mysql'),
            'total_properties' => $total_properties,
            'imported_count' => $imported_count,
            'skipped_count' => $skipped_count,
            'updated_count' => $updated_count, // Güncellenen ilan sayısı
            'total_images' => $total_images,
            'skipped_images' => $skipped_images,
            'errors' => $errors,
            'execution_time' => microtime(true) - $this->start_time,
            'memory_peak' => memory_get_peak_usage(true),
            'update_existing' => $update_existing,
            'duplicate_check' => isset($_POST['duplicate_check']) && $_POST['duplicate_check'] === '1'
        ));
        
        return array(
            'message' => $message,
            'imported_count' => $imported_count,
            'skipped_count' => $skipped_count,
            'updated_count' => $updated_count, // Güncellenen ilan sayısı
            'total_images' => $total_images,
            'skipped_images' => $skipped_images,
            'errors' => $errors,
            'execution_time' => round(microtime(true) - $this->start_time, 2),
            'memory_peak' => $this->format_bytes(memory_get_peak_usage(true))
        );
    }
    
    /**
     * Process import
     */
    private function process_import() {
        $json_file = $_FILES['json_file'];
        
        if ($json_file['error'] === UPLOAD_ERR_OK) {
            $json_content = file_get_contents($json_file['tmp_name']);
            $properties_data = json_decode($json_content, true);
            
            if (json_last_error() === JSON_ERROR_NONE && isset($properties_data['İlan Listesi'])) {
                $imported_count = 0;
                $skipped_count = 0;
                $total_images = 0;
                $skipped_images = 0;
                $errors = array();
                
                foreach ($properties_data['İlan Listesi'] as $property) {
                    $update_existing = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';
                    $result = $this->create_property_from_json($property, $update_existing);
                    if ($result['success']) {
                        $imported_count++;
                        if (isset($result['images_count'])) {
                            $total_images += $result['images_count'];
                        }
                        if (isset($result['skipped_images'])) {
                            $skipped_images += $result['skipped_images'];
                        }
                    } elseif (isset($result['skipped']) && $result['skipped']) {
                        $skipped_count++;
                    } else {
                        $errors[] = $result['error'];
                    }
                }
                
                $this->message = "İşlem tamamlandı! $imported_count ilan başarıyla aktarıldı.";
                if ($skipped_count > 0) {
                    $this->message .= " $skipped_count ilan zaten mevcut olduğu için atlandı.";
                }
                if ($total_images > 0) {
                    $this->message .= " Toplam $total_images görsel yüklendi.";
                }
                if ($skipped_images > 0) {
                    $this->message .= " $skipped_images görsel bulunamadığı için atlandı.";
                }
                if (!empty($errors)) {
                    $this->message .= " Hatalar: " . implode(', ', $errors);
                }
                
                // Önemli not ekle
                if ($imported_count > 0) {
                    $this->message .= "<br><br><strong>⚠️ Önemli Not:</strong><br>";
                    $this->message .= "• Galeri görselleri için post düzenleme sayfasında 'Güncelle' butonuna tıklayın<br>";
                    $this->message .= "• Bu Meta Box plugin'inin galeriyi doğru şekilde yüklemesi için gerekli";
                }
                
                $this->message_type = 'success';
            } else {
                $this->message = "JSON dosyası okunamadı veya geçersiz format.";
                $this->message_type = 'error';
            }
        } else {
            $this->message = "Dosya yüklenirken hata oluştu.";
            $this->message_type = 'error';
        }
    }
    
    /**
     * Clean price format
     */
    private function clean_price_format($price) {
        // "8.150.000 TL" formatını "8150000" olarak temizle
        // Önce "TL", "₺", "/" gibi para birimi sembollerini kaldır
        $price = str_replace(['TL', '₺', '/', ' '], '', $price);
        
        // Sonra sadece rakamları al
        $price = preg_replace('/[^\d]/', '', $price);
        
        // Eğer fiyat çok uzunsa (örn: 815000000000) sadece ilk 10 haneyi al
        if (strlen($price) > 10) {
            $price = substr($price, 0, 10);
        }
        
        return $price;
    }
    
    /**
     * Upload image from sahibinden folder to WordPress media library
     */
    private function upload_image_from_sahibinden($image_filename) {
        // WordPress ana dizinindeki sahibinden klasörü yolu
        $sahibinden_path = ABSPATH . 'sahibinden/';
        $image_path = $sahibinden_path . $image_filename;
        
        // Dosya var mı kontrol et
        if (!file_exists($image_path)) {
            return false;
        }
        
        // Dosya boyutu kontrolü (çok büyük dosyaları atla)
        $file_size = filesize($image_path);
        if ($file_size > 10 * 1024 * 1024) { // 10MB'dan büyük dosyaları atla
            error_log("Skipping large image: $image_filename ($file_size bytes)");
            return false;
        }
        
        // Dosya türünü kontrol et
        $file_type = wp_check_filetype($image_filename, null);
        if (empty($file_type['type'])) {
            return false;
        }
        
        // WordPress upload dizinini al
        $upload_dir = wp_upload_dir();
        
        // Yeni dosya adı oluştur (duplicate olmasın)
        $new_filename = wp_unique_filename($upload_dir['path'], $image_filename);
        $new_file_path = $upload_dir['path'] . '/' . $new_filename;
        
        // Dosyayı kopyala (stream ile optimize edilmiş)
        if (!$this->copy_file_optimized($image_path, $new_file_path)) {
            return false;
        }
        
        // WordPress medya kütüphanesine ekle
        $attachment = array(
            'post_mime_type' => $file_type['type'],
            'post_title' => preg_replace('/\.[^.]+$/', '', $image_filename),
            'post_content' => '',
            'post_status' => 'inherit'
        );
        
        $attach_id = wp_insert_attachment($attachment, $new_file_path);
        
        if (is_wp_error($attach_id)) {
            return false;
        }
        
        // Gerekli resim boyutlarını oluştur (async olarak)
        $this->generate_image_sizes_async($attach_id, $new_file_path);
        
        return $attach_id;
    }
    
    /**
     * Optimized file copy with memory management
     */
    private function copy_file_optimized($source, $destination) {
        $source_handle = fopen($source, 'rb');
        $dest_handle = fopen($destination, 'wb');
        
        if (!$source_handle || !$dest_handle) {
            return false;
        }
        
        $buffer_size = 8192; // 8KB buffer
        $copied = 0;
        
        while (!feof($source_handle)) {
            $data = fread($source_handle, $buffer_size);
            if ($data === false) {
                break;
            }
            
            if (fwrite($dest_handle, $data) === false) {
                break;
            }
            
            $copied += strlen($data);
            
            // Her 1MB'da bir memory temizliği
            if ($copied % (1024 * 1024) === 0) {
                $this->cleanup_memory();
            }
        }
        
        fclose($source_handle);
        fclose($dest_handle);
        
        return $copied > 0;
    }
    
    /**
     * Generate image sizes asynchronously
     */
    private function generate_image_sizes_async($attach_id, $file_path) {
        // Background'da resim boyutları oluştur
        wp_schedule_single_event(time() + 1, 'generate_image_sizes_async', array($attach_id, $file_path));
    }
    
    /**
     * Optimize for large imports
     */
    private function optimize_for_large_imports() {
        // Memory limit artır (eğer mümkünse)
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', '1G'); // 1GB memory
            @ini_set('max_execution_time', 1800); // 30 dakika
            @ini_set('max_input_time', 1800);
            @ini_set('post_max_size', '100M');
            @ini_set('upload_max_filesize', '100M');
        }
        
        // WordPress memory limit artır
        if (defined('WP_MEMORY_LIMIT')) {
            @ini_set('memory_limit', WP_MEMORY_LIMIT);
        }
        
        // Garbage collection'ı etkinleştir
        if (function_exists('gc_enable')) {
            gc_enable();
        }
        
        // WordPress cache optimizasyonu
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        
        // Database optimizasyonu
        global $wpdb;
        if ($wpdb) {
            $wpdb->query('SET SESSION wait_timeout = 1800'); // 30 dakika
            $wpdb->query('SET SESSION interactive_timeout = 1800'); // 30 dakika
        }
    }
    
    /**
     * Cleanup memory during import
     */
    private function cleanup_memory() {
        // WordPress cache temizliği
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        
        // Object cache temizliği
        if (function_exists('wp_cache_delete_group')) {
            wp_cache_delete_group('property');
        }
        
        // Garbage collection
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        
        // Memory kullanımını log'la
        $memory_usage = memory_get_usage(true);
        $memory_limit = ini_get('memory_limit');
        
        // Memory kullanımı %80'i geçerse uyarı ver
        if ($memory_usage > (0.8 * $this->parse_memory_limit($memory_limit))) {
            error_log("WARNING: Memory usage high: " . $this->format_bytes($memory_usage) . " / $memory_limit");
        }
        
        error_log("Memory usage: " . $this->format_bytes($memory_usage) . " / $memory_limit");
    }
    
    /**
     * Parse memory limit string to bytes
     */
    private function parse_memory_limit($memory_limit) {
        $unit = strtolower(substr($memory_limit, -1));
        $value = (int)substr($memory_limit, 0, -1);
        
        switch ($unit) {
            case 'g':
                return $value * 1024 * 1024 * 1024;
            case 'm':
                return $value * 1024 * 1024;
            case 'k':
                return $value * 1024;
            default:
                return $value;
        }
    }
    
    /**
     * Update AJAX progress
     */
    private function update_ajax_progress($progress, $message) {
        // AJAX progress güncelleme (real-time için)
        if (function_exists('wp_remote_post')) {
            wp_remote_post(admin_url('admin-ajax.php'), array(
                'body' => array(
                    'action' => 'update_progress',
                    'progress' => $progress,
                    'message' => $message
                )
            ));
        }
    }
    
    /**
     * Format bytes to human readable
     */
    private function format_bytes($bytes, $precision = 2) {
        $units = array('B', 'KB', 'MB', 'GB', 'TB');
        
        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }
        
        return round($bytes, $precision) . ' ' . $units[$i];
    }
    
    /**
     * Advanced error logging
     */
    private function log_error($message, $level = 'ERROR', $context = array()) {
        $timestamp = current_time('Y-m-d H:i:s');
        $memory_usage = memory_get_usage(true);
        $memory_peak = memory_get_peak_usage(true);
        
        $log_entry = sprintf(
            "[%s] [%s] %s | Memory: %s | Peak: %s | Context: %s\n",
            $timestamp,
            $level,
            $message,
            $this->format_bytes($memory_usage),
            $this->format_bytes($memory_peak),
            json_encode($context)
        );
        
        // Error log dosyasına yaz
        if (is_writable(dirname($this->error_log_file))) {
            file_put_contents($this->error_log_file, $log_entry, FILE_APPEND | LOCK_EX);
        }
        
        // WordPress error log'a da yaz
        error_log("Bulk Property Importer: " . $message);
        
        // Import history'e ekle
        $this->import_history[] = array(
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message,
            'context' => $context,
            'memory_usage' => $memory_usage,
            'memory_peak' => $memory_peak
        );
    }
    
    /**
     * Performance monitoring
     */
    private function log_performance($action, $data = array()) {
        $execution_time = microtime(true) - $this->start_time;
        $memory_usage = memory_get_usage(true);
        
        $this->log_error("Performance: $action completed in " . round($execution_time, 2) . "s", 'INFO', array_merge($data, array(
            'execution_time' => $execution_time,
            'memory_usage' => $memory_usage
        )));
    }
    
    /**
     * Trigger Meta Box save for gallery images
     */
    private function trigger_meta_box_save($post_id, $image_ids) {
        // Meta Box plugin'i için galeriyi otomatik kaydetme
        // Bu fonksiyon Meta Box'ın kendi save hook'larını tetikler
        
        // Meta Box'ın beklediği tam formatı kullan
        $_POST['fave_property_images'] = $image_ids;
        $_POST['fave_property_images_hidden'] = '1';
        $_POST['fave_property_images_meta'] = 'yes';
        
        // Meta Box save hook'unu manuel olarak tetikle
        if (function_exists('rwmb_meta') && class_exists('RWMB_Field')) {
            // Meta Box plugin'i aktifse
            do_action('rwmb_save_post', $post_id);
            do_action('rwmb_after_save_post', $post_id);
        }
        
        // Alternatif olarak wp_update_post kullanarak Meta Box hook'larını tetikle
        wp_update_post(array(
            'ID' => $post_id,
            'post_modified' => current_time('mysql'),
            'post_modified_gmt' => current_time('mysql', 1)
        ));
        
        // Meta alanları temizle
        unset($_POST['fave_property_images']);
        unset($_POST['fave_property_images_hidden']);
        unset($_POST['fave_property_images_meta']);
    }
    
    /**
     * Create property post from JSON data
     */
    private function create_property_from_json($property_data, $update_existing = false) {
        // Prepare property data
        $property_title = sanitize_text_field($property_data['Başlık'] ?? 'İsimsiz İlan');
        $property_content = wp_kses_post($property_data['Açıklama'] ?? '');
        $property_price = sanitize_text_field($property_data['Fiyat'] ?? '');
        $property_address = sanitize_text_field($property_data['Adres'] ?? '');
        
        // Create post data
        $post_data = array(
            'post_title'    => $property_title,
            'post_content'  => $property_content,
            'post_status'   => 'publish',
            'post_type'     => 'property',
            'post_author'   => get_current_user_id(),
        );
        
        // Insert post
        $post_id = wp_insert_post($post_data);
        
        if (is_wp_error($post_id)) {
            return array('success' => false, 'error' => $post_id->get_error_message());
        }
        
        // Set property meta fields
        if (isset($property_data['Özellikler'])) {
            $features = $property_data['Özellikler'];
            
            // Basic property details
            if (isset($features['Emlak Tipi'])) {
                $property_type = sanitize_text_field($features['Emlak Tipi']);
                
                // Meta field olarak kaydet
                update_post_meta($post_id, 'fave_property_type', $property_type);
                
                // Taxonomy olarak da bağla - string olarak bağla, ID değil
                $term = term_exists($property_type, 'property_type');
                if (!$term) {
                    $term = wp_insert_term($property_type, 'property_type');
                }
                if (!is_wp_error($term)) {
                    // String olarak bağla, ID değil
                    wp_set_object_terms($post_id, $property_type, 'property_type');
                }
            }
            
            if (isset($features['m² (Brüt)'])) {
                update_post_meta($post_id, 'fave_property_size', sanitize_text_field($features['m² (Brüt)']));
                // Boyut öneki olarak m² ayarla
                update_post_meta($post_id, 'fave_property_size_prefix', 'm²');
            }
            
            if (isset($features['Oda Sayısı'])) {
                update_post_meta($post_id, 'fave_property_bedrooms', sanitize_text_field($features['Oda Sayısı']));
            }
            
            if (isset($features['Banyo Sayısı'])) {
                update_post_meta($post_id, 'fave_property_bathrooms', sanitize_text_field($features['Banyo Sayısı']));
            }
            
            if (isset($features['Bina Yaşı'])) {
                update_post_meta($post_id, 'fave_property_year', sanitize_text_field($features['Bina Yaşı']));
            }
            
            if (isset($features['Bulunduğu Kat'])) {
                update_post_meta($post_id, 'fave_property_floor', sanitize_text_field($features['Bulunduğu Kat']));
                // Kat alanına da ekle
                update_post_meta($post_id, 'fave_property_garage', sanitize_text_field($features['Bulunduğu Kat']));
            }
            
            if (isset($features['Kat Sayısı'])) {
                update_post_meta($post_id, 'fave_property_floors', sanitize_text_field($features['Kat Sayısı']));
                // Bina katı alanına da ekle
                update_post_meta($post_id, 'fave_property_garage_size', sanitize_text_field($features['Kat Sayısı']));
            }
            
            if (isset($features['Isıtma'])) {
                update_post_meta($post_id, 'fave_heating', sanitize_text_field($features['Isıtma']));
            }
            
            if (isset($features['Balkon'])) {
                update_post_meta($post_id, 'fave_balcony', $features['Balkon'] === 'Var' ? '1' : '0');
            }
            
            if (isset($features['Asansör'])) {
                update_post_meta($post_id, 'fave_elevator', $features['Asansör'] === 'Var' ? '1' : '0');
            }
            
            if (isset($features['Otopark'])) {
                update_post_meta($post_id, 'fave_parking', sanitize_text_field($features['Otopark']));
            }
            
            if (isset($features['Site İçerisinde'])) {
                update_post_meta($post_id, 'fave_in_subdivision', $features['Site İçerisinde'] === 'Evet' ? '1' : '0');
            }
            
            if (isset($features['Site Adı'])) {
                update_post_meta($post_id, 'fave_subdivision_name', sanitize_text_field($features['Site Adı']));
            }
            
            if (isset($features['Krediye Uygun'])) {
                update_post_meta($post_id, 'fave_mortgage', $features['Krediye Uygun'] === 'Evet' ? '1' : '0');
            }
            
            if (isset($features['Tapu Durumu'])) {
                update_post_meta($post_id, 'fave_property_status', sanitize_text_field($features['Tapu Durumu']));
            }
            
            if (isset($features['Kimden'])) {
                update_post_meta($post_id, 'fave_property_owner', sanitize_text_field($features['Kimden']));
            }
        }
        
        // Set price
        if ($property_price) {
            // Fiyat formatını düzelt
            $clean_price = $this->clean_price_format($property_price);
            update_post_meta($post_id, 'fave_property_price', $clean_price);
            update_post_meta($post_id, 'fave_property_price_label', 'TL');
            
            // Fiyat meta alanlarını da ayarla
            update_post_meta($post_id, 'fave_property_price_second', $clean_price);
            // update_post_meta($post_id, 'fave_property_price_postfix', 'TL'); // Bu alanı boş bırak
        }
        
        // Fiyat etiketleri
        update_post_meta($post_id, 'fave_property_price_prefix', ''); // Boş bırak
        // update_post_meta($post_id, 'fave_property_price_postfix', 'TL'); // Bu alanı boş bırak
        
        // Set address
        if ($property_address) {
            update_post_meta($post_id, 'fave_property_address', $property_address);
            
            // Harita için adres bilgisini ayarla
            update_post_meta($post_id, 'fave_property_map_address', $property_address);
            
            // Emlak Haritasını göster olarak ayarla
            update_post_meta($post_id, 'fave_property_map', '1');
            
            // Ülke olarak Türkiye (TR) seç
            update_post_meta($post_id, 'fave_property_country', 'TR');
            
            // Parse address for city, state, area
            $address_parts = explode('/', $property_address);
            if (count($address_parts) >= 2) {
                update_post_meta($post_id, 'fave_property_state', sanitize_text_field(trim($address_parts[0])));
                update_post_meta($post_id, 'fave_property_city', sanitize_text_field(trim($address_parts[1])));
                if (count($address_parts) >= 3) {
                    update_post_meta($post_id, 'fave_property_area', sanitize_text_field(trim($address_parts[2])));
                }
            }
            
            // İlçe bilgisini de ayarla (property_city taxonomy'sine bağla)
            if (count($address_parts) >= 2) {
                $district = sanitize_text_field(trim($address_parts[1])); // İkinci kısım: Başakşehir
                
                // İlçe taxonomy'sine ekle ve bağla
                $district_term = term_exists($district, 'property_city');
                if (!$district_term) {
                    $district_term = wp_insert_term($district, 'property_city');
                }
                if (!is_wp_error($district_term)) {
                    // String olarak bağla
                    wp_set_object_terms($post_id, $district, 'property_city');
                }
            }
            
            // Şehir bilgisini de ayarla (property_state taxonomy'sine bağla)
            if (count($address_parts) >= 1) {
                $city = sanitize_text_field(trim($address_parts[0])); // İlk kısım: İstanbul
                
                // Şehir taxonomy'sine ekle ve bağla
                $city_term = term_exists($city, 'property_state');
                if (!$city_term) {
                    $city_term = wp_insert_term($city, 'property_state');
                }
                if (!is_wp_error($city_term)) {
                    // String olarak bağla
                    wp_set_object_terms($post_id, $city, 'property_state');
                }
            }
            
            // Mahalle bilgisini de ayarla (property_area taxonomy'sine bağla)
            if (count($address_parts) >= 3) {
                $neighborhood = sanitize_text_field(trim($address_parts[2])); // Üçüncü kısım: Ziya Gökalp Mh.
                
                // Mahalle taxonomy'sine ekle ve bağla
                $neighborhood_term = term_exists($neighborhood, 'property_area');
                if (!$neighborhood_term) {
                    $neighborhood_term = wp_insert_term($neighborhood, 'property_area');
                }
                if (!is_wp_error($neighborhood_term)) {
                    // String olarak bağla
                    wp_set_object_terms($post_id, $neighborhood, 'property_area');
                }
            }
        }
        
        // Set location coordinates
        if (isset($property_data['Konum'])) {
            $coordinates = explode(',', $property_data['Konum']);
            if (count($coordinates) == 2) {
                update_post_meta($post_id, 'fave_property_location', $property_data['Konum']);
                update_post_meta($post_id, 'fave_property_latitude', trim($coordinates[0]));
                update_post_meta($post_id, 'fave_property_longitude', trim($coordinates[1]));
            }
        }
        
        // Set categories - şu anda kullanılmıyor
        // if (isset($property_data['Kategoriler'])) {
        //     $categories = explode(',', $property_data['Kategoriler']);
        //     $category_ids = array();
        //     
        //     foreach ($categories as $category) {
        //         $category = trim($category);
        //         if ($category) {
        //             $term = term_exists($category, 'property_type');
        //             if (!$term) {
        //                 $term = wp_insert_term($category, 'property_type');
        //             }
        //             if (!is_wp_error($term)) {
        //                 $category_ids[] = $term['term_id'];
        //             }
        //         }
        //     }
        //     
        //     if (!empty($category_ids)) {
        //         wp_set_object_terms($post_id, $category_ids, 'property_type');
        //     }
        // }
        
        // Set property status (Satılık/Kiralık)
        if (strpos(strtolower($property_data['Kategoriler'] ?? ''), 'satılık') !== false) {
            wp_set_object_terms($post_id, 'Satılık', 'property_status');
        } elseif (strpos(strtolower($property_data['Kategoriler'] ?? ''), 'kiralık') !== false) {
            wp_set_object_terms($post_id, 'Kiralık', 'property_status');
        }
        
        // Set property categories (Emlak, Arsa, Satılık, etc.)
        if (isset($property_data['Kategoriler'])) {
            $categories = explode(',', $property_data['Kategoriler']);
            $category_terms = array();
            
            foreach ($categories as $category) {
                $category = trim($category);
                if ($category && $category !== 'null' && $category !== 'false' && $category !== '') {
                    // Kategoriyi property_type taxonomy'sine ekle
                    $term = term_exists($category, 'property_type');
                    if (!$term) {
                        $term = wp_insert_term($category, 'property_type');
                    }
                    if (!is_wp_error($term)) {
                        $category_terms[] = $category;
                    }
                }
            }
            
            // Tüm kategorileri property_type taxonomy'sine bağla
            if (!empty($category_terms)) {
                wp_set_object_terms($post_id, $category_terms, 'property_type');
            }
        }
        
        // Set property features as custom fields
        if (isset($property_data['Özellikler'])) {
            $selected_features = array();
            
            foreach ($property_data['Özellikler'] as $feature_key => $feature_value) {
                if ($feature_value && $feature_value !== 'null' && $feature_value !== 'false') {
                    $meta_key = 'fave_' . sanitize_key($feature_key);
                    update_post_meta($post_id, $meta_key, sanitize_text_field($feature_value));
                    
                    // Sadece "Evet" değerli özellikleri property_feature taxonomy'sine ekle
                    if ($feature_value === 'Evet' || $feature_value === 'true' || $feature_value === '1') {
                        $selected_features[] = $feature_key;
                    }
                }
            }
            
            // Seçilen özellikleri property_feature taxonomy'sine bağla
            if (!empty($selected_features)) {
                // Duplicate'leri kaldır
                $selected_features = array_unique($selected_features);
                
                foreach ($selected_features as $feature) {
                    $term = term_exists($feature, 'property_feature');
                    if (!$term) {
                        $term = wp_insert_term($feature, 'property_feature');
                    }
                }
                // String olarak bağla
                wp_set_object_terms($post_id, $selected_features, 'property_feature');
            }
            
            // Ek detayları da ekle (Evet, Hayır, Belirtilmemiş dışındaki tüm değerler)
            if (isset($property_data['Özellikler'])) {
                $additional_features = array();
                $feature_index = 0;
                
                foreach ($property_data['Özellikler'] as $feature_key => $feature_value) {
                    // Sadece Evet, Belirtilmemiş dışındaki ve null/false/boş olmayan özellikleri ekle (Hayır dahil)
                    if ($feature_value && 
                        $feature_value !== 'null' && 
                        $feature_value !== 'false' && 
                        $feature_value !== '' && 
                        $feature_value !== 'Evet' && 
                        $feature_value !== 'true' && 
                        $feature_value !== '1' &&
                        $feature_value !== 'Belirtilmemiş') {
                        $additional_features[$feature_index] = array(
                            'fave_additional_feature_title' => $feature_key,
                            'fave_additional_feature_value' => $feature_value
                        );
                        $feature_index++;
                    }
                }
                
                if (!empty($additional_features)) {
                    // Ek özellikleri etkinleştir
                    update_post_meta($post_id, 'fave_additional_features_enable', 'enable');
                    // Ek özellikleri kaydet
                    update_post_meta($post_id, 'additional_features', $additional_features);
                }
            }
        }
        
        // Emlak Kimliği alanını ayarla
        if (isset($property_data['İlan no'])) {
            $ilan_no = sanitize_text_field($property_data['İlan no']);
            
            // Duplicate kontrol ve güncelleme modu kontrol et
            $duplicate_check_enabled = isset($_POST['duplicate_check']) && $_POST['duplicate_check'] === '1';
            $update_existing_enabled = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';
            
            // İkisi de açıksa, duplicate kontrol'ü kapat (güncelleme modu öncelikli)
            if ($duplicate_check_enabled && $update_existing_enabled) {
                $duplicate_check_enabled = false;
            }
            
            if ($duplicate_check_enabled) {
                // Duplicate kontrol açık: Aynı ilan kodu varsa yükleme
                $existing_property = get_posts(array(
                    'post_type' => 'property',
                    'meta_query' => array(
                        array(
                            'key' => 'fave_property_id',
                            'value' => $ilan_no,
                            'compare' => '='
                        )
                    ),
                    'post_status' => 'any',
                    'posts_per_page' => 1
                ));
                
                if (!empty($existing_property)) {
                    // İlan zaten mevcut, yükleme
                    wp_delete_post($post_id, true); // true = kalıcı olarak sil
                    return array('success' => false, 'skipped' => true, 'error' => 'Bu emlak numarası zaten mevcut: ' . $ilan_no);
                } else {
                    // İlan mevcut değil, ekle
                    update_post_meta($post_id, 'fave_property_id', $ilan_no);
                }
                
            } elseif ($update_existing_enabled) {
                // Güncelleme modu açık: Mevcut ilan varsa değiştir
                $existing_property = get_posts(array(
                    'post_type' => 'property',
                    'meta_query' => array(
                        array(
                            'key' => 'fave_property_id',
                            'value' => $ilan_no,
                            'compare' => '='
                        )
                    ),
                    'post_status' => 'any',
                    'posts_per_page' => 1
                ));
                
                if (!empty($existing_property)) {
                    // Mevcut ilanı sil ve yeniden oluştur
                    $existing_post_id = $existing_property[0]->ID;
                    wp_delete_post($existing_post_id, true); // true = kalıcı olarak sil
                    
                    // Mevcut ilan silindi mesajını log'la
                    $this->log_error("Mevcut ilan silindi ve yeniden oluşturulacak: ID $existing_post_id, İlan No: $ilan_no", 'INFO');
                    
                    // Emlak numarasını yeni post'a ekle
                    update_post_meta($post_id, 'fave_property_id', $ilan_no);
                    
                    // Bu ilan güncellendi olarak işaretle
                    $this->current_updated = true;
                } else {
                    // İlan mevcut değil, direkt ekle
                    update_post_meta($post_id, 'fave_property_id', $ilan_no);
                }
                
            } else {
                // İkisi de kapalı: Hiç kontrol yapmadan direkt ekle
                update_post_meta($post_id, 'fave_property_id', $ilan_no);
            }
        }
        
        // Set property images
        if (isset($property_data['Aktif Görsel Listesi']) && is_array($property_data['Aktif Görsel Listesi'])) {
            $image_ids = array();
            $uploaded_images = array();
            $images_count = 0;
            $skipped_images = 0;
            
            foreach ($property_data['Aktif Görsel Listesi'] as $image_filename) {
                // Görseli sahibinden klasöründen WordPress medya kütüphanesine yükle
                $attachment_id = $this->upload_image_from_sahibinden($image_filename);
                
                if ($attachment_id) {
                    $image_ids[] = $attachment_id;
                    $uploaded_images[] = $image_filename;
                    $images_count++;
                } else {
                    // Görsel bulunamadı, atla
                    $skipped_images++;
                }
            }
            
            if (!empty($image_ids)) {
                // İlk görseli öne çıkan görsel olarak ayarla
                set_post_thumbnail($post_id, $image_ids[0]);
                
                // Meta Box plugin'i için fave_property_images meta alanını doğru formatta kaydet
                // Meta Box, attachment ID'leri string olarak virgülle ayrılmış bekleyebilir
                $image_ids_string = implode(',', $image_ids);
                update_post_meta($post_id, 'fave_property_images', $image_ids_string);
                
                // Alternatif olarak array formatında da kaydet
                update_post_meta($post_id, 'fave_property_images_array', $image_ids);
                
                // Meta Box plugin'i için ek meta alanları (otomatik yenileme için)
                update_post_meta($post_id, '_fave_property_images', $image_ids_string);
                update_post_meta($post_id, '_fave_property_images_meta', 'yes');
                
                // Houzez tema özellikleri için ek meta alanları
                update_post_meta($post_id, 'fave_property_images_count', count($image_ids));
                update_post_meta($post_id, 'fave_property_images_uploaded', $uploaded_images);
                
                // Galeri görselleri için ek meta alanları (Houzez tema uyumluluğu)
                update_post_meta($post_id, 'fave_property_images_count', count($image_ids));
                
                // Galeri görsellerini sıralı olarak kaydet (WordPress array formatında)
                $gallery_images = array();
                foreach ($image_ids as $index => $image_id) {
                    $gallery_images[] = array(
                        'ID' => $image_id,
                        'url' => wp_get_attachment_url($image_id),
                        'title' => get_the_title($image_id),
                        'alt' => get_post_meta($image_id, '_wp_attachment_image_alt', true)
                    );
                }
                
                // Galeri görsellerini Houzez formatında kaydet
                update_post_meta($post_id, 'fave_property_images_gallery', $gallery_images);
                
                // Meta Box plugin'i için otomatik save işlemi tetikleme
                // Bu Meta Box'ın kendi save hook'larını çalıştırır
                $this->trigger_meta_box_save($post_id, $image_ids);
                
                // Meta Box plugin'i için ek meta alanları ekle
                // Bu alanlar Meta Box'ın galeriyi otomatik göstermesi için gerekli
                update_post_meta($post_id, '_fave_property_images_meta_box', 'yes');
                update_post_meta($post_id, '_fave_property_images_updated', current_time('mysql'));
                update_post_meta($post_id, '_fave_property_images_count', count($image_ids));
                
                // Meta Box plugin'i için gerekli tüm meta alanları
                foreach ($image_ids as $index => $image_id) {
                    update_post_meta($post_id, '_fave_property_images_' . $index, $image_id);
                }
            }
            
            // Görsel istatistiklerini result'a ekle
            $this->current_images_count = $images_count;
            $this->current_skipped_images = $skipped_images;
            $this->debug_image_ids = $image_ids;
        }
        
        // Performance log'u ekle
        $this->log_performance('Property Creation', array(
            'post_id' => $post_id,
            'images_count' => $this->current_images_count ?? 0,
            'skipped_images' => $this->current_skipped_images ?? 0
        ));
        
        return array(
            'success' => true, 
            'post_id' => $post_id,
            'images_count' => $this->current_images_count ?? 0,
            'skipped_images' => $this->current_skipped_images ?? 0,
            'updated' => $this->current_updated ?? false // Güncellenen ilan bilgisi
        );
    }
    
    /**
     * Save import history
     */
    private function save_import_history($data) {
        $history_file = WP_CONTENT_DIR . '/logs/import-history.json';
        $history = array();
        
        if (file_exists($history_file)) {
            $history = json_decode(file_get_contents($history_file), true) ?: array();
        }
        
        // Son 100 import'u tut
        $history[] = $data;
        if (count($history) > 100) {
            $history = array_slice($history, -100);
        }
        
        file_put_contents($history_file, json_encode($history, JSON_PRETTY_PRINT));
    }
    
    /**
     * AJAX handler for import history
     */
    public function ajax_get_import_history() {
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            wp_send_json_error('Güvenlik hatası!');
        }
        
        $history_file = WP_CONTENT_DIR . '/logs/import-history.json';
        if (file_exists($history_file)) {
            $history = json_decode(file_get_contents($history_file), true) ?: array();
            wp_send_json_success($history);
        } else {
            wp_send_json_success(array());
        }
    }
    
    /**
     * AJAX handler for retry failed import
     */
    public function ajax_retry_failed_import() {
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            wp_send_json_error('Güvenlik hatası!');
        }
        
        if (!isset($_POST['import_id'])) {
            wp_send_json_error('Import ID bulunamadı!');
        }
        
        // Bu fonksiyon gelecekte implement edilecek
        wp_send_json_success(array('message' => 'Retry özelliği yakında eklenecek!'));
    }
    
    /**
     * AJAX handler for import settings
     */
    public function ajax_get_import_settings() {
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            wp_send_json_error('Güvenlik hatası!');
        }
        
        $settings = array(
            'duplicate_check_enabled' => true,
            'update_existing_enabled' => true,
            'max_execution_time' => ini_get('max_execution_time'),
            'memory_limit' => ini_get('memory_limit'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size')
        );
        
        wp_send_json_success($settings);
    }
    
    /**
     * AJAX handler for error log
     */
    public function ajax_get_error_log() {
        if (!wp_verify_nonce($_POST['nonce'], 'bulk_property_importer_nonce')) {
            wp_send_json_error('Güvenlik hatası!');
        }
        
        if (file_exists($this->error_log_file)) {
            $log_content = file_get_contents($this->error_log_file);
            if ($log_content === false) {
                wp_send_json_error('Error log okunamadı!');
            }
            wp_send_json_success($log_content);
        } else {
            wp_send_json_success('');
        }
    }
    
    /**
     * Display admin page
     */
    private function display_admin_page() {
        ?>
        <div class="wrap">
            <h1>🚀 Toplu İlan Aktarım Sistemi</h1>
            
            <?php if (isset($this->message)): ?>
                <div class="notice notice-<?php echo $this->message_type; ?> is-dismissible">
                    <p><?php echo $this->message; ?></p>
                </div>
            <?php endif; ?>
            
            <div class="card" style="width: 100%; max-width: none;">
                <h2>📁 JSON Dosyası Yükle</h2>

                <!-- Progress Bar -->
                <div id="import-progress" style="display: none; margin: 20px 0;">
                    <div class="progress-bar" style="background: #f0f0f0; border-radius: 4px; overflow: hidden;">
                        <div class="progress-fill" style="background: #0073aa; height: 20px; width: 0%; transition: width 0.3s ease;"></div>
                    </div>
                    <p id="progress-text" style="text-align: center; margin: 10px 0; font-weight: bold;">Hazırlanıyor...</p>
                    

                </div>
                
                <!-- Result Message -->
                <div id="import-result" style="display: none; margin: 20px 0;"></div>
                
                <form id="import-form" method="post" enctype="multipart/form-data">
                    <table class="form-table" style="width: 100%;">
                        <tr>
                            <th scope="row" style="width: 200px;">
                                <label for="json_file">JSON Dosyası:</label>
                            </th>
                            <td style="width: calc(100% - 200px);">
                                <input type="file" id="json_file" name="json_file" accept=".json" required style="width: 100%;">
                                <p class="description">Desteklenen format: JSON dosyası</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="duplicate_check">Duplicate Kontrol:</label>
                            </th>
                            <td>
                                <input type="checkbox" id="duplicate_check" name="duplicate_check" value="1" onchange="checkCheckboxConflict(this, 'update_existing')">
                                <label for="duplicate_check">Aynı emlak numarasına sahip ilanları yükleme</label>
                                <p class="description">Bu seçenek işaretliyse, aynı emlak numarasına sahip ilanlar tekrar yüklenmez.</p>
                                <p class="description"><strong>💡 Varsayılan:</strong> Kapalı - Direkt yükleme modu</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="update_existing">Güncelleme Modu:</label>
                            </th>
                            <td>
                                <input type="checkbox" id="update_existing" name="update_existing" value="1" onchange="checkCheckboxConflict(this, 'duplicate_check')">
                                <label for="update_existing">Mevcut ilanları güncelle (silip yeniden oluştur)</label>
                                <p class="description">Bu seçenek işaretliyse, aynı emlak numarasına sahip mevcut ilanlar silinip yeniden oluşturulur.</p>
                                <p class="description"><strong>⚠️ Dikkat:</strong> Bu işlem mevcut ilanları kalıcı olarak siler!</p>
                                <p class="description"><strong>💡 Varsayılan:</strong> Kapalı - Direkt yükleme modu</p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row">
                                <label>Görsel Yükleme:</label>
                            </th>
                            <td>
                                <p><strong>✅ Otomatik görsel yükleme aktif</strong></p>
                                <p class="description">JSON'daki görseller otomatik olarak WordPress ana dizinindeki <code>sahibinden/</code> klasöründen alınıp medya kütüphanesine yüklenecek.</p>
                                <p class="description">Görsel yolu: <code><?php echo ABSPATH; ?>sahibinden/</code></p>
                                <p class="description"><strong>📸 Görsel Yönetimi:</strong></p>
                                <ul class="description" style="margin-left: 20px;">
                                    <li>• İlk görsel → <strong>Öne çıkan görsel</strong> olarak ayarlanır</li>
                                    <li>• Tüm görseller → <strong>Emlak galerisi</strong>ne eklenir</li>
                                    <li>• Bulunamayan görseller otomatik atlanır</li>
                                    <li>• Houzez tema ile tam uyumlu</li>
                                    <li>• <strong>⚠️ Galeri için post düzenleme gerekebilir</strong></li>
                                    <li>• <strong>💡 Çözüm:</strong> İlan oluşturulduktan sonra "Düzenle" → "Güncelle" yapın</li>
                                </ul>
                                
                                <div style="background: #fff3cd; border: 1px solid #ffeaa7; border-radius: 4px; padding: 15px; margin: 15px 0;">
                                    <h4 style="margin: 0 0 10px 0; color: #856404;">🚨 ÖNEMLİ UYARI!</h4>
                                    <p style="margin: 0; color: #856404; font-weight: bold;">
                                        <strong>⚠️ İşlem %100 tamamlanana kadar:</strong>
                                    </p>
                                    <ul style="margin: 10px 0 0 20px; color: #856404;">
                                        <li>• Bu ekrandan çıkmayın</li>
                                        <li>• Sayfayı yenilemeyin (F5)</li>
                                        <li>• Tarayıcı sekmesini kapatmayın</li>
                                        <li>• Tarayıcıyı kapatmayın</li>
                                        <li>• Bilgisayarı yeniden başlatmayın</li>
                                    </ul>
                                    <p style="margin: 10px 0 0 0; color: #856404; font-style: italic;">
                                        <strong>💡 İşlem tamamlanana kadar bekleyin!</strong>
                                    </p>
                                </div>
                                

                            </td>
                        </tr>
                    </table>
                    
                    <button type="submit" id="import-button" class="button button-primary" style="font-size: 16px; padding: 10px 20px;">
                        🚀 İlanları Aktar
                    </button>
                </form>
                
                <!-- Import History Section -->
                <hr style="margin: 30px 0;">
                <h2>📊 Import Geçmişi & Performance</h2>
                <div id="import-history-container">
                    <button type="button" id="load-history-btn" class="button button-secondary">
                        📊 Import Geçmişini Yükle
                    </button>
                    <div id="history-content" style="display: none; margin-top: 20px;"></div>
                </div>
                
                <!-- Error Log Section -->
                <hr style="margin: 30px 0;">
                <h2>📝 Error Log & Monitoring</h2>
                <div id="error-log-container">
                    <button type="button" id="view-error-log-btn" class="button button-secondary">
                        📝 Error Log'u Görüntüle
                    </button>
                    <div id="error-log-content" style="display: none; margin-top: 20px;"></div>
                </div>
            </div>
        </div>
        
        <style>
        .card {
            background: #fff;
            border: 1px solid #ccd0d4;
            border-radius: 4px;
            margin-top: 20px;
            padding: 20px;
            box-shadow: 0 1px 1px rgba(0,0,0,.04);
        }
        .card h2 {
            margin-top: 0;
            color: #23282d;
            border-bottom: 1px solid #eee;
            padding-bottom: 10px;
        }
        .form-table th {
            width: 200px;
        }
        
        /* Progress Bar Styles */
        .progress-bar {
            background: #f0f0f0;
            border-radius: 4px;
            overflow: hidden;
            margin: 20px 0;
        }
        
        .progress-fill {
            background: linear-gradient(90deg, #0073aa, #005a87);
            height: 20px;
            width: 0%;
            transition: width 0.2s ease-out;
            border-radius: 4px;
            position: relative;
            overflow: hidden;
        }
        
        .progress-fill::after {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3), transparent);
            animation: shimmer 2s infinite;
        }
        
        @keyframes shimmer {
            0% { left: -100%; }
            100% { left: 100%; }
        }
        
        #progress-text {
            text-align: center;
            margin: 10px 0;
            font-weight: bold;
            color: #0073aa;
        }
        
        #import-result {
            margin: 20px 0;
        }
        
        #import-button {
            font-size: 16px !important;
            padding: 10px 20px !important;
            height: auto !important;
        }
        
        #import-button:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        /* Import History Styles */
        .import-history-table {
            margin-top: 20px;
        }
        
        .import-history-table table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .import-history-table th,
        .import-history-table td {
            padding: 8px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }
        
        .import-history-table th {
            background-color: #f9f9f9;
            font-weight: bold;
        }
        
        .success {
            color: #46b450;
            font-weight: bold;
        }
        
        .update {
            color: #0073aa;
            font-weight: bold;
        }
        
        .warning {
            color: #ffb900;
            font-weight: bold;
        }
        
        .error {
            color: #dc3232;
            font-weight: bold;
        }
        
        .neutral {
            color: #666;
            font-weight: normal;
        }
        
        .info {
            color: #00a0d2;
            font-weight: bold;
        }
        
        .total {
            color: #23282d;
            font-weight: bold;
        }
        
        .date {
            color: #0073aa;
            font-weight: bold;
        }
        
        .settings {
            color: #666;
            font-weight: normal;
        }
        
        /* Tablo başlık stilleri */
        .date-header {
            color: #0073aa;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .total-header {
            color: #23282d;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .success-header {
            color: #46b450;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .update-header {
            color: #0073aa;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .warning-header {
            color: #ffb900;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .images-header {
            color: #00a0d2;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .time-header {
            color: #ff6b35;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .memory-header {
            color: #8c8f94;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        .settings-header {
            color: #666;
            font-weight: bold;
            background-color: #f9f9f9;
        }
        
        /* Error Log Styles */
        .error-log-content pre {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            line-height: 1.4;
            background: #f5f5f5;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 15px;
            max-height: 400px;
            overflow-y: auto;
        }
        
        /* Section Headers */
        hr {
            border: none;
            border-top: 2px solid #e5e5e5;
            margin: 30px 0;
        }
        
        h2 {
            color: #23282d;
            border-bottom: 1px solid #eee;
            padding-bottom: 10px;
            margin-top: 30px;
        }
        </style>
        <?php
    }
}

// Initialize plugin
new BulkPropertyImporter();
