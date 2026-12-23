<?php
define('ABSPATH', sys_get_temp_dir() . '/');
define('IR_DIR', dirname(__DIR__) . '/');
define('IR_URL', 'https://esempio.it/wp-content/plugins/integra-report/');
define('DAY_IN_SECONDS', 86400);
$GLOBALS['opts'] = ['ir_studio' => 'Integra Consulting', 'ir_sito' => 'www.integra.example', 'ir_consulente' => 'Dott. Mario Esempio — Dottore Commercialista'];
function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function wp_date($f, $ts = null) { return date($f, $ts ?? time()); }
function wp_rand() { return mt_rand(); }
function sanitize_file_name($s) { return preg_replace('/[^A-Za-z0-9._-]/', '_', $s); }
function wp_tempnam($s) { return tempnam(sys_get_temp_dir(), 'ir'); }
function wp_get_current_user() { return new class { public $display_name = 'Tester'; function exists() { return true; } }; }
function wp_upload_dir() { return ['basedir' => sys_get_temp_dir() . '/ir-test-uploads']; }
function wp_mkdir_p($d) { return @mkdir($d, 0777, true); }
function trailingslashit($s){return rtrim($s,'/').'/';}
function get_userdata($i){return null;}
function apply_filters($t, $v) { return $v; }
function wp_check_filetype($n) { return ['type' => 'application/pdf']; }
// Client API per i test: le funzioni di supporto (modelli, costi, memoria) sono quelle vere;
// la chiamata all'API e l'allegato dei file sono sostituiti da una risposta predefinita.
eval('?>' . str_replace('final class IR_Claude', 'class IR_Claude_Real', file_get_contents(IR_DIR . 'includes/class-ir-claude.php')));
final class IR_Claude extends IR_Claude_Real
{
    public static array $calls = [];
    public static string $reply = '';
    public static ?Closure $during = null; // simula ciò che accade mentre l'AI risponde
    public static function call(string $system, array $content, ?array $schema, string $purpose, ...$rest): array
    {
        self::$calls[] = ['system' => $system, 'content' => $content, 'schema' => $schema];
        if (self::$during) {
            (self::$during)();
        }
        return ['text' => self::$reply, 'blocks' => [['text' => self::$reply, 'citations' => []]], 'usage' => ['input' => 1, 'output' => 1, 'cache_read' => 0, 'cache_write' => 0], 'model' => 'test', 'stop_reason' => 'end_turn'];
    }
    public static function file_block(int $report_id, array $file, bool $citations, ?string $title = null, ...$rest): array
    {
        return ['type' => 'document', 'source' => ['type' => 'text', 'mediaType' => 'text/plain', 'data' => 'x'], 'title' => $title ?? $file['name'], 'citations' => ['enabled' => $citations]];
    }
}
require IR_DIR . 'includes/class-ir-openapi.php';
require IR_DIR . 'includes/class-ir-charts.php';
foreach (['catalog','params','format','store','text-converter','extractor','dataset','calculator','context','tables','writer','document','docx'] as $c) require IR_DIR . "includes/class-ir-$c.php";
