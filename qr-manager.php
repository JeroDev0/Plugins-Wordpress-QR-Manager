<?php
/**
 * Plugin Name: QR Manager - Seguimiento de QR
 * Description: Genera QR (apuntan a tu dominio), registra cada escaneo en la base de datos y muestra estadísticas en el admin.
 * Version: 0.2
 * Author: JeroDev
 * Text Domain: qr-manager
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// --- Constantes ---
define('QRM_DB_VERSION', '0.1');
define('QRM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('QRM_PLUGIN_URL', plugin_dir_url(__FILE__));

// --- Activation: crear tablas y flush rewrite rules ---
register_activation_hook(__FILE__, 'qrm_activate');
function qrm_activate() {
    qrm_create_db();
    // Añadir reglas de reescritura y forzar flush
    qrm_add_rewrite_rules();
    flush_rewrite_rules();
}

register_deactivation_hook(__FILE__, 'qrm_deactivate');
function qrm_deactivate() {
    // flush reglas
    flush_rewrite_rules();
}

// --- Crear tablas ---
function qrm_create_db() {
    global $wpdb;
    $table_codes = $wpdb->prefix . 'qrm_codes';
    $table_logs  = $wpdb->prefix . 'qrm_logs';
    $charset_collate = $wpdb->get_charset_collate();

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    $sql1 = "CREATE TABLE $table_codes (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      code varchar(100) NOT NULL,
      title varchar(191) NOT NULL,
      target_url text NOT NULL,
      created_at datetime NOT NULL,
      active tinyint(1) NOT NULL DEFAULT 1,
      PRIMARY KEY (id),
      UNIQUE KEY code (code)
    ) $charset_collate;";

    $sql2 = "CREATE TABLE $table_logs (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      code_id bigint(20) unsigned NOT NULL,
      ip varchar(100) DEFAULT '',
      user_agent text,
      referer text,
      device varchar(50) DEFAULT '',
      country varchar(100) DEFAULT '',
      city varchar(100) DEFAULT '',
      created_at datetime NOT NULL,
      PRIMARY KEY (id),
      KEY code_id (code_id)
    ) $charset_collate;";

    dbDelta($sql1);
    dbDelta($sql2);

    add_option('qrm_db_version', QRM_DB_VERSION);
}

// --- Rewrites para /qr/{code} ---
add_action('init', 'qrm_add_rewrite_rules');
function qrm_add_rewrite_rules() {
    add_rewrite_rule('^qr/([^/]+)/?','index.php?qr_code=$matches[1]','top');
    add_filter('query_vars', function($vars){
        $vars[] = 'qr_code';
        return $vars;
    });
}

// --- Capturar el request y redirigir (log antes de redirect) ---
add_action('template_redirect', 'qrm_maybe_handle_qr');
function qrm_maybe_handle_qr() {
    $code = get_query_var('qr_code');
    if ( ! $code ) return;

    global $wpdb;
    $table_codes = $wpdb->prefix . 'qrm_codes';
    $table_logs  = $wpdb->prefix . 'qrm_logs';

    $row = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $table_codes WHERE code = %s AND active = 1 LIMIT 1", $code) );

    if ( ! $row ) {
        // 404 si no existe
        status_header(404);
        echo 'QR inválido';
        exit;
    }

    // Preparar datos para log
    $ip = qrm_get_ip();
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';
    $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw($_SERVER['HTTP_REFERER']) : '';
    $device = qrm_detect_device($ua);

    // Inserta log
    $wpdb->insert( $table_logs, array(
        'code_id'    => $row->id,
        'ip'         => $ip,
        'user_agent' => $ua,
        'referer'    => $referer,
        'device'     => $device,
        'created_at' => current_time('mysql')
    ), array('%d','%s','%s','%s','%s','%s') );

    // Redirigir (302)
    wp_redirect( esc_url_raw( $row->target_url ), 302 );
    exit;
}

// --- Helpers: IP y device detection ---
function qrm_get_ip() {
    if ( ! empty( $_SERVER['HTTP_CLIENT_IP'] ) ) {
        return sanitize_text_field( $_SERVER['HTTP_CLIENT_IP'] );
    }
    if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
        $list = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return sanitize_text_field( trim( $list[0] ) );
    }
    return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '';
}

function qrm_detect_device($ua) {
    $ua = strtolower($ua);
    if ( preg_match('/mobile|android|iphone|ipad|tablet/', $ua) ) return 'mobile';
    return 'desktop';
}

// --- Admin menu ---
add_action('admin_menu', 'qrm_admin_menu');
function qrm_admin_menu() {
    add_menu_page('QR Manager', 'QR Manager', 'manage_options', 'qrm_manager', 'qrm_admin_page', 'dashicons-qrcode', 58);
    // Subpages can ser tabs dentro de la misma página
}

// --- Registrar scripts/styles para admin ---
add_action('admin_enqueue_scripts', 'qrm_admin_assets');
function qrm_admin_assets($hook) {
    // sólo cargar en nuestras páginas si el slug coincide
    if ( strpos($hook, 'toplevel_page_qrm_manager') === false ) return;

    // Chart.js
    wp_enqueue_script('qrm-chartjs', 'https://cdn.jsdelivr.net/npm/chart.js', array(), null, true);
    // QRCode.js para generar códigos QR
    wp_enqueue_script('qrm-qrcodejs', 'https://cdn.jsdelivr.net/npm/qrcode@1.5.3/build/qrcode.min.js', array(), null, true);
    // Nuestro JS para stats
    wp_enqueue_script('qrm-admin-js', QRM_PLUGIN_URL . 'assets/qrm-admin.js', array('jquery','qrm-chartjs'), null, true);
    wp_localize_script('qrm-admin-js', 'qrm_ajax', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('qrm_nonce')
    ));
    wp_enqueue_style('qrm-admin-css', QRM_PLUGIN_URL . 'assets/qrm-admin.css');
}

// --- Admin page (campos y stats) ---
function qrm_admin_page() {
    if ( ! current_user_can('manage_options') ) wp_die('No autorizado');

    global $wpdb;
    $table_codes = $wpdb->prefix . 'qrm_codes';
    $table_logs  = $wpdb->prefix . 'qrm_logs';

    // Manejo POST para crear/editar/eliminar campaña
    // Crear
    if ( isset($_POST['qrm_action']) && $_POST['qrm_action'] === 'create' ) {
        check_admin_referer('qrm_create_action','qrm_nonce_field');

        $title = sanitize_text_field( $_POST['title'] );
        $target = esc_url_raw( $_POST['target_url'] );
        $code = isset($_POST['code']) && $_POST['code'] ? sanitize_title( $_POST['code'] ) : sanitize_title($title);
        if ( empty($code) ) $code = 'c' . time();

        // Evitar colisión
        $orig = $code; $i=1;
        while ( $wpdb->get_var( $wpdb->prepare("SELECT id FROM $table_codes WHERE code = %s", $code) ) ) {
            $code = $orig . '-' . $i; $i++;
        }

        $wpdb->insert( $table_codes, array(
            'code' => $code,
            'title' => $title,
            'target_url' => $target,
            'created_at' => current_time('mysql'),
            'active' => 1
        ), array('%s','%s','%s','%s','%d') );

        echo '<div class="updated"><p>Campaña creada: <strong>'.esc_html($title).'</strong></p></div>';
    }

    // Borrar
    if ( isset($_GET['qrm_action']) && $_GET['qrm_action'] === 'delete' && isset($_GET['id']) ) {
        if ( ! current_user_can('manage_options') ) wp_die('No autorizado');
        check_admin_referer('qrm_delete_' . intval($_GET['id']));
        $id = intval($_GET['id']);
        $wpdb->delete( $table_codes, array('id' => $id), array('%d') );
        $wpdb->delete( $table_logs, array('code_id' => $id), array('%d') );
        echo '<div class="updated"><p>Campaña eliminada.</p></div>';
    }

    // Editar (simple toggle active)
    if ( isset($_GET['qrm_action']) && $_GET['qrm_action'] === 'toggle' && isset($_GET['id']) ) {
        if ( ! current_user_can('manage_options') ) wp_die('No autorizado');
        check_admin_referer('qrm_toggle_' . intval($_GET['id']));
        $id = intval($_GET['id']);
        $row = $wpdb->get_row( $wpdb->prepare("SELECT active FROM $table_codes WHERE id=%d", $id) );
        $new = $row->active ? 0 : 1;
        $wpdb->update( $table_codes, array('active' => $new), array('id' => $id), array('%d'), array('%d') );
        echo '<div class="updated"><p>Estado cambiado.</p></div>';
    }

    // Listado campañas
    $campaigns = $wpdb->get_results("SELECT * FROM $table_codes ORDER BY created_at DESC");

    // Vista: formulario + lista
    ?>
    <div class="wrap">
        <h1>QR Manager</h1>

        <h2>Crear nueva campaña / QR</h2>
        <form method="post" style="max-width:800px;">
            <?php wp_nonce_field('qrm_create_action','qrm_nonce_field'); ?>
            <input type="hidden" name="qrm_action" value="create" />
            <table class="form-table">
                <tr>
                    <th><label>Título</label></th>
                    <td><input type="text" name="title" required style="width:100%" /></td>
                </tr>
                <tr>
                    <th><label>URL destino</label></th>
                    <td><input type="url" name="target_url" required placeholder="https://tusitio.com/landing?utm_source=qr..." style="width:100%" /></td>
                </tr>
                <tr>
                    <th><label>Código / slug (opcional)</label></th>
                    <td><input type="text" name="code" placeholder="ej: flyer-sept" style="width:100%" /><p class="description">Si lo dejas vacío se genera desde el título.</p></td>
                </tr>
            </table>
            <p><button class="button button-primary">Crear campaña y generar QR</button></p>
        </form>

        <hr>

        <h2>Campañas</h2>
        <table class="widefat striped">
            <thead><tr>
                <th>ID</th><th>Título</th><th>Código</th><th>URL redir</th><th>QR</th><th>Creada</th><th>Acciones</th>
            </tr></thead>
            <tbody>
            <?php if ( $campaigns ) {
                foreach ($campaigns as $c) {
                    $qr_page = site_url( '/qr/' . $c->code );
                    // SOLUCIÓN 1: Usar QR Server API
                    $qr_img = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($qr_page);
                    
                    $stats_link = admin_url('admin.php?page=qrm_manager&tab=stats&campaign_id=' . intval($c->id));
                    echo '<tr>';
                    echo '<td>' . intval($c->id) . '</td>';
                    echo '<td>' . esc_html($c->title) . '</td>';
                    echo '<td>' . esc_html($c->code) . '</td>';
                    echo '<td><a href="'.esc_url($qr_page).'" target="_blank">'.esc_html($qr_page).'</a></td>';
                    echo '<td>';
                    // Opción A: Imagen directa desde API externa
                    echo '<img src="'.esc_url($qr_img).'" width="80" height="80" alt="QR" style="border:1px solid #ddd;" /><br>';
                    // Opción B: Canvas generado con JavaScript
                    echo '<canvas id="qr-canvas-'.intval($c->id).'" width="80" height="80" style="border:1px solid #ddd; display:none;"></canvas>';
                    echo '<button type="button" class="button-secondary" onclick="generateQRCanvas('.intval($c->id).', \''.esc_js($qr_page).'\')">Generar QR Local</button>';
                    echo '</td>';
                    echo '<td>' . esc_html($c->created_at) . '</td>';
                    echo '<td>';
                    // borrar
                    $del_nonce = wp_create_nonce('qrm_delete_' . intval($c->id));
                    $toggle_nonce = wp_create_nonce('qrm_toggle_' . intval($c->id));
                    $delete_url = admin_url('admin.php?page=qrm_manager&qrm_action=delete&id=' . intval($c->id) . '&_wpnonce=' . $del_nonce);
                    $toggle_url = admin_url('admin.php?page=qrm_manager&qrm_action=toggle&id=' . intval($c->id) . '&_wpnonce=' . $toggle_nonce);
                    echo '<a class="button" href="'.esc_url($stats_link).'">Ver stats</a> ';
                    echo '<a class="button" href="'.esc_url($toggle_url).'">'.($c->active ? 'Desactivar' : 'Activar').'</a> ';
                    echo '<a class="button" onclick="return confirm(\'Eliminar campaña y logs? Esta acción no tiene vuelta atrás.\')" href="'.esc_url($delete_url).'">Eliminar</a>';
                    echo '</td>';
                    echo '</tr>';
                }
            } else {
                echo '<tr><td colspan="7">No hay campañas aún.</td></tr>';
            } ?>
            </tbody>
        </table>

        <hr />

        <h2>Estadísticas</h2>
        <p>Ve a la pestaña <strong>QR Manager → Estadísticas</strong> o usa el botón "Ver stats" para una campaña.</p>
    </div>

    <script>
    // Función para generar QR con JavaScript (alternativa local)
    function generateQRCanvas(id, url) {
        if (typeof QRCode !== 'undefined') {
            const canvas = document.getElementById('qr-canvas-' + id);
            canvas.style.display = 'block';
            QRCode.toCanvas(canvas, url, {width: 80, height: 80}, function (error) {
                if (error) console.error(error);
            });
        } else {
            alert('Librería QRCode.js no cargada');
        }
    }
    </script>
    <?php
}

// --- Página de estadísticas (separada por query param tab=stats). ---
add_action('admin_init', 'qrm_stats_page_route');
function qrm_stats_page_route() {
    // página actual es nuestra y hay tab stats
    if ( isset($_GET['page']) && $_GET['page'] === 'qrm_manager' && isset($_GET['tab']) && $_GET['tab'] === 'stats' ) {
        add_action('admin_notices', 'qrm_stats_admin_render');
    }
}

function qrm_stats_admin_render() {
    if ( ! current_user_can('manage_options') ) return;
    global $wpdb;
    $table_codes = $wpdb->prefix . 'qrm_codes';

    $campaigns = $wpdb->get_results("SELECT id, title FROM $table_codes ORDER BY created_at DESC");

    $selected = isset($_GET['campaign_id']) ? intval($_GET['campaign_id']) : ( $campaigns ? intval($campaigns[0]->id) : 0 );
    ?>
    <style>
    .qrm-stats-wrap { max-width:1000px; background:#fff;padding:20px;border:1px solid #ddd; }
    </style>
    <div class="wrap qrm-stats-wrap">
        <h1>Estadísticas QR</h1>
        <form id="qrm-stats-form">
            <label>Campaña</label>
            <select name="campaign_id" id="qrm-campaign">
                <?php foreach ($campaigns as $c) {
                    echo '<option value="'.intval($c->id).'" '.($selected==intval($c->id)?'selected':'').'>'.esc_html($c->title).'</option>';
                } ?>
            </select>

            <label style="margin-left:20px">Rango</label>
            <select name="range" id="qrm-range">
                <option value="7">Últimos 7 días</option>
                <option value="30" selected>Últimos 30 días</option>
                <option value="90">Últimos 90 días</option>
            </select>

            <button class="button" id="qrm-load-stats" type="button">Cargar</button>
            <button class="button" id="qrm-export-csv" type="button">Exportar CSV</button>
        </form>

        <h2>Visitas por día</h2>
        <canvas id="qrm-chart" width="800" height="300"></canvas>

        <h3 id="qrm-total">Total: 0</h3>
    </div>

    <script>
    (function($){
        function fetchStats() {
            var campaign = $('#qrm-campaign').val();
            var range = $('#qrm-range').val();
            var data = {
                action: 'qrm_get_stats',
                campaign_id: campaign,
                range: range,
                _wpnonce: '<?php echo wp_create_nonce('qrm_nonce') ?>'
            };
            $.post(ajaxurl, data, function(res){
                if (!res || !res.success) {
                    alert('Error cargando stats');
                    return;
                }
                var labels = res.data.labels;
                var values = res.data.values;
                $('#qrm-total').text('Total: ' + res.data.total);
                // Chart.js
                if (window.qrmChart) window.qrmChart.destroy();
                var ctx = document.getElementById('qrm-chart').getContext('2d');
                window.qrmChart = new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: labels,
                        datasets: [{
                            label: 'Scans',
                            data: values,
                            borderWidth: 1
                        }]
                    },
                    options: {
                        scales: { y: { beginAtZero: true, precision:0 } }
                    }
                });
            });
        }

        $('#qrm-load-stats').on('click', fetchStats);
        $('#qrm-export-csv').on('click', function(){
            var campaign = $('#qrm-campaign').val();
            var range = $('#qrm-range').val();
            // descarga CSV: abrimos una URL admin-ajax.php?action=qrm_export_csv&...
            var url = ajaxurl + '?action=qrm_export_csv&campaign_id='+campaign+'&range='+range+'&_wpnonce=<?php echo wp_create_nonce('qrm_nonce') ?>';
            window.location = url;
        });

        // Cargar al inicio
        jQuery(document).ready(function(){ fetchStats(); });
    })(jQuery);
    </script>
    <?php
}

// --- AJAX handler que devuelve agregados por día ---
add_action('wp_ajax_qrm_get_stats', 'qrm_ajax_get_stats');
function qrm_ajax_get_stats() {
    if ( ! current_user_can('manage_options') ) wp_send_json_error('no autorizado');
    check_ajax_referer('qrm_nonce');

    global $wpdb;
    $table_logs = $wpdb->prefix . 'qrm_logs';

    $campaign_id = isset($_POST['campaign_id']) ? intval($_POST['campaign_id']) : 0;
    $range_days = isset($_POST['range']) ? intval($_POST['range']) : 30;
    if ($range_days <= 0) $range_days = 30;

    $end = current_time('Y-m-d 23:59:59');
    $start = date('Y-m-d 00:00:00', strtotime("-{$range_days} days", current_time('timestamp')) );

    $sql = $wpdb->prepare("SELECT DATE(created_at) as day, COUNT(*) as cnt
        FROM $table_logs
        WHERE code_id = %d AND created_at BETWEEN %s AND %s
        GROUP BY day
        ORDER BY day ASC", $campaign_id, $start, $end);

    $rows = $wpdb->get_results($sql);

    // Construir labels para cada día del rango
    $labels = array();
    $values = array();
    $period = new DatePeriod( new DateTime($start), new DateInterval('P1D'), (new DateTime($end))->modify('+1 day') );
    $map = array();
    foreach ($rows as $r) $map[$r->day] = intval($r->cnt);

    $total = 0;
    foreach ($period as $d) {
        $lab = $d->format('Y-m-d');
        $labels[] = $lab;
        $v = isset($map[$lab]) ? $map[$lab] : 0;
        $values[] = $v;
        $total += $v;
    }

    wp_send_json_success(array('labels'=>$labels,'values'=>$values,'total'=>$total));
}

// --- Export CSV ---
add_action('wp_ajax_qrm_export_csv', 'qrm_ajax_export_csv');
function qrm_ajax_export_csv() {
    if ( ! current_user_can('manage_options') ) wp_die('No autorizado');
    check_admin_referer('qrm_nonce');

    global $wpdb;
    $table_logs = $wpdb->prefix . 'qrm_logs';
    $campaign_id = isset($_GET['campaign_id']) ? intval($_GET['campaign_id']) : 0;
    $range_days = isset($_GET['range']) ? intval($_GET['range']) : 30;
    if ($range_days <= 0) $range_days = 30;

    $end = current_time('Y-m-d 23:59:59');
    $start = date('Y-m-d 00:00:00', strtotime("-{$range_days} days", current_time('timestamp')) );

    $sql = $wpdb->prepare("SELECT id, ip, user_agent, referer, device, country, city, created_at
        FROM $table_logs
        WHERE code_id = %d AND created_at BETWEEN %s AND %s
        ORDER BY created_at ASC", $campaign_id, $start, $end);

    $rows = $wpdb->get_results($sql);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=qr_logs_' . $campaign_id . '_' . date('Ymd') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, array('id','ip','user_agent','referer','device','country','city','created_at'));

    foreach ($rows as $r) {
        fputcsv($output, array($r->id, $r->ip, $r->user_agent, $r->referer, $r->device, $r->country, $r->city, $r->created_at));
    }
    exit;
}

// --- FIN del plugin ---