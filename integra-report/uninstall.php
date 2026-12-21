<?php
/**
 * Disinstallazione: rimuove impostazioni e capability.
 * I report e i documenti caricati NON vengono cancellati automaticamente, per evitare perdite
 * accidentali di dati dei clienti: eliminarli dall'interfaccia prima di disinstallare, se necessario.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
foreach (['ir_api_key', 'ir_model', 'ir_model_extract', 'ir_model_write', 'ir_model_extract_simple', 'ir_model_write_analytic', 'ir_cache_days', 'ir_effort_extract', 'ir_effort_write', 'ir_studio', 'ir_sito', 'ir_consulente', 'ir_max_mb', 'ir_params_override', 'ir_openapi_key', 'ir_openapi_endpoint', 'ir_openapi_url', 'ir_openapi_price', 'ir_openapi_risk', 'ir_openapi_risk_url', 'ir_openapi_risk_price', 'ir_logo'] as $o) {
    delete_option($o);
}
foreach (['administrator', 'editor'] as $r) {
    $role = get_role($r);
    if ($role) {
        $role->remove_cap('use_integra_report');
    }
}
