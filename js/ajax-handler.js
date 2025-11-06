jQuery(document).ready(function($) {
    // Form submit handler
    $('#import-form').on('submit', function(e) {
        e.preventDefault();
        
        var formData = new FormData();
        var fileInput = $('#json_file')[0];
        var duplicateCheck = $('#duplicate_check').is(':checked') ? '1' : '0';
        var updateExisting = $('#update_existing').is(':checked') ? '1' : '0';
        
        if (!fileInput.files[0]) {
            alert('Lütfen bir JSON dosyası seçin!');
            return;
        }
        
        formData.append('action', 'bulk_property_upload');
        formData.append('nonce', bulk_importer_ajax.nonce);
        formData.append('json_file', fileInput.files[0]);
        formData.append('duplicate_check', duplicateCheck);
        formData.append('update_existing', updateExisting);
        
        // UI'yi güncelle
        $('#import-button').prop('disabled', true).text('🔄 İlanlar Aktarılıyor...');
        $('#import-progress').show();
        $('#import-result').hide();
        
        // Progress bar'ı sıfırla
        $('.progress-fill').css('width', '0%');
        $('#progress-text').text('Hazırlanıyor...');
        
        // Simulated progress başlat
        var progress = 0;
        var progressMessages = [
            'JSON dosyası analiz ediliyor...',
            'İlan verileri hazırlanıyor...',
            'Duplicate kontrol yapılıyor...',
            'Görseller işleniyor...',
            'Meta veriler ekleniyor...',
            'Database güncelleniyor...',
            'Cache temizleniyor...',
            'Son kontroller yapılıyor... Lütfen bu ekranı kapatmayınız!'
        ];
        var messageIndex = 0;
        
        var progressInterval = setInterval(function() {
            progress += Math.random() * 8 + 2; // 2-10 arası artış
            if (progress > 90) progress = 90; // %90'da dur
            
            // Her %10'da mesaj değiştir
            if (progress > messageIndex * 10 && messageIndex < progressMessages.length - 1) {
                messageIndex++;
            }
            
            $('.progress-fill').css('width', progress + '%');
            $('#progress-text').text(progressMessages[messageIndex] + ' ' + Math.round(progress) + '%');
        }, 300);
        
        // Progress interval'i global olarak sakla
        window.progressInterval = progressInterval;
        
        $.ajax({
            url: bulk_importer_ajax.ajax_url,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            xhr: function() {
                var xhr = new window.XMLHttpRequest();
                xhr.upload.addEventListener('progress', function(evt) {
                    if (evt.lengthComputable) {
                        var percentComplete = evt.loaded / evt.total;
                        $('.progress-fill').css('width', percentComplete * 100 + '%');
                        $('#progress-text').text('Dosya yükleniyor... ' + Math.round(percentComplete * 100) + '%');
                    }
                }, false);
                return xhr;
            },
            success: function(response) {
                if (response.success) {
                    var result = response.data;
                    
                    // Simulated progress'i durdur
                    if (window.progressInterval) {
                        clearInterval(window.progressInterval);
                        window.progressInterval = null;
                    }
                    
                    // Progress bar'ı tamamla
                    $('.progress-fill').css('width', '100%');
                    $('#progress-text').text('Tamamlandı!');
                    
                    // Sonuç mesajını göster
                    var resultHtml = '<div class="notice notice-success is-dismissible">';
                    resultHtml += '<p>' + result.message + '</p>';
                    resultHtml += '<p><strong>İstatistikler:</strong></p>';
                    resultHtml += '<ul>';
                    resultHtml += '<li>✅ Başarıyla aktarılan: ' + result.imported_count + ' ilan</li>';
                    if (result.updated_count > 0) {
                        resultHtml += '<li>🔄 Güncellenen: ' + result.updated_count + ' ilan (silinip yeniden oluşturuldu)</li>';
                    }
                    if (result.skipped_count > 0) {
                        resultHtml += '<li>⏭️ Atlanan: ' + result.skipped_count + ' ilan</li>';
                    }
                    if (result.total_images > 0) {
                        resultHtml += '<li>📸 Yüklenen görseller: ' + result.total_images + ' adet</li>';
                    }
                    if (result.skipped_images > 0) {
                        resultHtml += '<li>⚠️ Atlanan görseller: ' + result.skipped_images + ' adet</li>';
                    }
                    if (result.execution_time) {
                        resultHtml += '<li>⏱️ İşlem süresi: ' + result.execution_time + ' saniye</li>';
                    }
                    if (result.memory_peak) {
                        resultHtml += '<li>💾 Maksimum bellek: ' + result.memory_peak + '</li>';
                    }
                    resultHtml += '</ul>';
                    resultHtml += '</div>';
                    
                    $('#import-result').html(resultHtml).show();
                    
                    // Form'u temizle
                    $('#json_file').val('');
                    
                } else {
                    // Simulated progress'i durdur
                    if (window.progressInterval) {
                        clearInterval(window.progressInterval);
                        window.progressInterval = null;
                    }
                    
                    $('#import-result').html('<div class="notice notice-error is-dismissible"><p>❌ Hata: ' + response.data + '</p></div>').show();
                }
            },
            error: function(xhr, status, error) {
                // Simulated progress'i durdur
                if (window.progressInterval) {
                    clearInterval(window.progressInterval);
                    window.progressInterval = null;
                }
                
                $('#import-result').html('<div class="notice notice-error is-dismissible"><p>❌ AJAX Hatası: ' + error + '</p></div>').show();
            },
            complete: function() {
                // Simulated progress'i durdur
                if (window.progressInterval) {
                    clearInterval(window.progressInterval);
                    window.progressInterval = null;
                }
                
                // UI'yi geri yükle
                $('#import-button').prop('disabled', false).text('🚀 İlanları Aktar');
                
                // 3 saniye sonra progress bar'ı gizle
                setTimeout(function() {
                    $('#import-progress').hide();
                }, 3000);
            }
        });
    });
    
    // Import History yükleme
    $('#load-history-btn').on('click', function() {
        var $btn = $(this);
        var $container = $('#history-content');
        
        $btn.prop('disabled', true).text('📊 Yükleniyor...');
        
        $.ajax({
            url: bulk_importer_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'get_import_history',
                nonce: bulk_importer_ajax.nonce
            },
            success: function(response) {
                if (response.success && response.data.length > 0) {
                    // Tarihe göre sırala (en yeni en üstte)
                    var sortedData = response.data.sort(function(a, b) {
                        return new Date(b.timestamp) - new Date(a.timestamp);
                    });
                    
                    var historyHtml = '<div class="import-history-table">';
                    historyHtml += '<table class="wp-list-table widefat fixed striped">';
                    historyHtml += '<thead><tr>';
                    historyHtml += '<th class="date-header">📅 Tarih ⬇️</th>';
                    historyHtml += '<th class="total-header">📊 Toplam İlan</th>';
                    historyHtml += '<th class="success-header">✅ Başarılı</th>';
                    historyHtml += '<th class="update-header">🔄 Güncellenen</th>';
                    historyHtml += '<th class="warning-header">⏭️ Atlanan</th>';
                    historyHtml += '<th class="images-header">📸 Görseller</th>';
                    historyHtml += '<th class="time-header">⏱️ Süre</th>';
                    historyHtml += '<th class="memory-header">💾 Bellek</th>';
                    historyHtml += '<th class="settings-header">⚙️ Ayarlar</th>';
                    historyHtml += '</tr></thead><tbody>';
                    
                    sortedData.forEach(function(item) {
                        var date = new Date(item.timestamp).toLocaleString('tr-TR');
                        var settings = '';
                        if (item.duplicate_check && !item.update_existing) {
                            settings = '🔒 Duplicate Kontrol';
                        } else if (item.update_existing && !item.duplicate_check) {
                            settings = '🔄 Güncelleme Modu';
                        } else if (item.duplicate_check && item.update_existing) {
                            settings = '⚠️ Çakışma (Güncelleme öncelikli)';
                        } else {
                            settings = '⚡ Direkt Yükleme';
                        }
                        
                        // Güncellenen ilan sayısını göster
                        var updatedCount = item.updated_count || 0;
                        var updatedCell = updatedCount > 0 ? '<span class="update">' + updatedCount + '</span>' : '0';
                        
                        // Renkli veri hücreleri için CSS class'ları
                        var totalClass = 'total';
                        var importedClass = item.imported_count > 0 ? 'success' : 'error';
                        var updatedClass = item.updated_count > 0 ? 'update' : 'neutral';
                        var skippedClass = item.skipped_count > 0 ? 'warning' : 'neutral';
                        var imagesClass = item.total_images > 0 ? 'success' : 'neutral';
                        var timeClass = item.execution_time && item.execution_time < 30 ? 'success' : 
                                      (item.execution_time && item.execution_time < 60 ? 'warning' : 'error');
                        var memoryClass = 'info';
                        
                        historyHtml += '<tr>';
                        historyHtml += '<td class="date">' + date + '</td>';
                        historyHtml += '<td class="' + totalClass + '">' + item.total_properties + '</td>';
                        historyHtml += '<td class="' + importedClass + '">' + item.imported_count + '</td>';
                        historyHtml += '<td class="' + updatedClass + '">' + updatedCell + '</td>';
                        historyHtml += '<td class="' + skippedClass + '">' + item.skipped_count + '</td>';
                        historyHtml += '<td class="' + imagesClass + '">' + item.total_images + ' (+' + item.skipped_images + ' atlandı)</td>';
                        historyHtml += '<td class="' + timeClass + '">' + (item.execution_time ? item.execution_time.toFixed(2) + 's' : 'N/A') + '</td>';
                        historyHtml += '<td class="' + memoryClass + '">' + (item.memory_peak || 'N/A') + '</td>';
                        historyHtml += '<td class="settings">' + settings + '</td>';
                        historyHtml += '</tr>';
                    });
                    
                    historyHtml += '</tbody></table>';
                    historyHtml += '<div style="margin-top: 15px; padding: 10px; background: #f9f9f9; border-radius: 4px; font-size: 12px; color: #666;">';
                    historyHtml += '<strong>📊 Sıralama:</strong> En yeni tarihli import işlemi en üstte gösterilir.';
                    historyHtml += '</div></div>';
                    $container.html(historyHtml);
                } else {
                    $container.html('<p>Henüz import geçmişi bulunmuyor.</p>');
                }
                $container.show();
            },
            error: function() {
                $container.html('<p class="error">Import geçmişi yüklenirken hata oluştu.</p>').show();
            },
            complete: function() {
                $btn.prop('disabled', false).text('📊 Import Geçmişini Yükle');
            }
        });
    });
    
    // Error Log görüntüleme
    $('#view-error-log-btn').on('click', function() {
        var $btn = $(this);
        var $container = $('#error-log-content');
        
        $btn.prop('disabled', true).text('📝 Yükleniyor...');
        
        $.ajax({
            url: bulk_importer_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'get_error_log',
                nonce: bulk_importer_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    if (response.data) {
                        $container.html('<div class="error-log-content"><pre>' + response.data + '</pre></div>');
                    } else {
                        $container.html('<p>Error log dosyası boş veya bulunamadı.</p>');
                    }
                } else {
                    $container.html('<p class="error">Error log yüklenirken hata oluştu.</p>');
                }
                $container.show();
            },
            error: function() {
                $container.html('<p class="error">Error log yüklenirken hata oluştu.</p>').show();
            },
            complete: function() {
                $btn.prop('disabled', false).text('📝 Error Log\'u Görüntüle');
            }
        });
    });
    
    // Duplicate Check ve Update Existing birlikte kontrol - ikisi de açık olamaz
    $('#duplicate_check').on('change', function() {
        var $this = $(this);
        var $updateExisting = $('#update_existing');
        
        if ($this.is(':checked') && $updateExisting.is(':checked')) {
            // Duplicate check açılmaya çalışıldığında update existing açıksa, duplicate check'i kapat
            $this.prop('checked', false);
            alert('⚠️ "Güncelleme Modu" açıkken "Duplicate Kontrol" açılamaz!\n\nİkisi aynı anda açık olamaz.');
            return false;
        }
    });
    
    $('#update_existing').on('change', function() {
        var $this = $(this);
        var $duplicateCheck = $('#duplicate_check');
        
        if ($this.is(':checked') && $duplicateCheck.is(':checked')) {
            // Update existing açılmaya çalışıldığında duplicate check açıksa, duplicate check'i kapat
            $duplicateCheck.prop('checked', false);
            alert('⚠️ "Güncelleme Modu" açıldığında "Duplicate Kontrol" otomatik kapatıldı!\n\nİkisi aynı anda açık olamaz.');
        }
    });
    
    // Ek güvenlik: click event'i de ekle
    $('#duplicate_check, #update_existing').on('click', function(e) {
        var $this = $(this);
        var $other = $this.attr('id') === 'duplicate_check' ? $('#update_existing') : $('#duplicate_check');
        
        // Eğer diğeri açıksa ve bu da açılmaya çalışılıyorsa engelle
        if ($other.is(':checked') && !$this.is(':checked')) {
            e.preventDefault();
            e.stopPropagation();
            alert('⚠️ İkisi aynı anda açık olamaz!\n\nÖnce diğer seçeneği kapatın.');
            return false;
        }
    });
    
    // Global fonksiyon: Checkbox çakışma kontrolü
    window.checkCheckboxConflict = function(checkbox, otherId) {
        var otherCheckbox = document.getElementById(otherId);
        
        if (checkbox.checked && otherCheckbox.checked) {
            if (checkbox.id === 'duplicate_check') {
                checkbox.checked = false;
                alert('⚠️ "Güncelleme Modu" açıkken "Duplicate Kontrol" açılamaz!\n\nİkisi aynı anda açık olamaz.');
            } else {
                otherCheckbox.checked = false;
                alert('⚠️ "Güncelleme Modu" açıldığında "Duplicate Kontrol" otomatik kapatıldı!\n\nİkisi aynı anda açık olamaz.');
            }
        }
    };
    
    // Sayfa yüklendiğinde mevcut durumu kontrol et
    setTimeout(function() {
        var duplicateCheck = $('#duplicate_check').is(':checked');
        var updateExisting = $('#update_existing').is(':checked');
        
        // Eğer ikisi de açıksa, duplicate check'i kapat (güncelleme modu öncelikli)
        if (duplicateCheck && updateExisting) {
            $('#duplicate_check').prop('checked', false);
            console.log('Duplicate check otomatik kapatıldı - güncelleme modu öncelikli');
        }
        
        // Ek kontrol: her iki checkbox'ın da event'lerini yeniden bağla
        $('#duplicate_check, #update_existing').off('change click').on('change', function() {
            var $this = $(this);
            var $other = $this.attr('id') === 'duplicate_check' ? $('#update_existing') : $('#duplicate_check');
            
            if ($this.is(':checked') && $other.is(':checked')) {
                if ($this.attr('id') === 'duplicate_check') {
                    $this.prop('checked', false);
                    alert('⚠️ "Güncelleme Modu" açıkken "Duplicate Kontrol" açılamaz!');
                } else {
                    $other.prop('checked', false);
                    alert('⚠️ "Güncelleme Modu" açıldığında "Duplicate Kontrol" otomatik kapatıldı!');
                }
            }
        });
    }, 200);
    
    // Update Existing checkbox değiştiğinde uyarı göster
    $('#update_existing').on('change', function() {
        if ($(this).is(':checked')) {
            if (!confirm('⚠️ DİKKAT!\n\nBu seçenek işaretliyse, aynı emlak numarasına sahip mevcut ilanlar kalıcı olarak silinip yeniden oluşturulacak!\n\nBu işlem geri alınamaz!\n\nDevam etmek istiyor musunuz?')) {
                $(this).prop('checked', false);
            }
        }
    });
});
