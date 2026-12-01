<?php
declare(strict_types=1);

// Standalone CLI verification for gTemplate form CSRF enforcement (inc/rest/resources/forms.php).
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);

class WP_REST_Response {
    public array $headers = [];
    public function __construct(public mixed $data, public int $status = 200) {}
    public function header(string $k, string $v): void { $this->headers[strtolower($k)] = $v; }
}

class FakeRestRequest {
    public function __construct(private array $params = [], private array $headers = []) {}
    public function get_params(): array { return $this->params; }
    public function get_param(string $k): mixed { return $this->params[$k] ?? null; }
    public function get_header(string $k): ?string { return $this->headers[strtolower($k)] ?? null; }
}

function register_rest_route(string $ns, string $route, array $args): void {}
function wp_create_nonce(string $action): string { return hash_hmac('sha256', $action, 'test-secret'); }
function wp_verify_nonce(string $nonce, string $action): int|false {
    return hash_equals(wp_create_nonce($action), $nonce) ? 1 : false;
}
function gtemplate_track_error(string $msg): void {}
function gtemplate_get_client_identifier(): string { return '127.0.0.1'; }
function gtemplate_get_site_id(): string { return 'test_site'; }
function gtemplate_gnode_keybased(): mixed { return null; }
function esc_url_raw(string $u): string { return $u; }
function home_url(string $p = ''): string { return 'https://example.test' . $p; }
function sanitize_key(string $k): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($k)); }
function sanitize_textarea_field(string $s): string { return trim($s); }
function is_email(string $e): bool { return filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }

require dirname(__DIR__) . '/inc/rest/resources/forms.php';

$pass = 0; $fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  ok   $name\n"; }
    else { $fail++; echo "  FAIL $name" . ($detail !== '' ? ": $detail" : '') . "\n"; }
};

$tokRes = gtemplate_rest_get_csrf_token(new FakeRestRequest());
$tok = (string) ($tokRes->data['token'] ?? '');
$check('GET /csrf-token returns 200 + token + no-store header',
    $tokRes->status === 200 && $tok !== '' && str_contains($tokRes->headers['cache-control'] ?? '', 'no-store'));

$baseForm = [
    'form_id' => 'feedback',
    '_form_load_time' => time() - 10,
    '_js_challenge' => 'gcore_test123',
    'consent' => '1',
    'note' => 'hello world from test',
];

$r1 = gtemplate_rest_submit_form(new FakeRestRequest($baseForm));
$check('POST /form/submit without token -> 403 invalid_csrf', $r1->status === 403 && ($r1->data['code'] ?? '') === 'invalid_csrf');

$r2 = gtemplate_rest_submit_form(new FakeRestRequest($baseForm + ['_csrf_token' => 'bogus']));
$check('POST /form/submit with bogus token -> 403 invalid_csrf', $r2->status === 403 && ($r2->data['code'] ?? '') === 'invalid_csrf');

$r3 = gtemplate_rest_submit_form(new FakeRestRequest($baseForm, ['x_csrf_token' => $tok]));
$check('POST /form/submit with valid X-CSRF-Token header passes CSRF (reaches storage=500)', $r3->status === 500, 'status=' . $r3->status);

$r4 = gtemplate_rest_submit_form(new FakeRestRequest($baseForm + ['_csrf_token' => $tok]));
$check('POST /form/submit with valid _csrf_token param passes CSRF (reaches storage=500)', $r4->status === 500, 'status=' . $r4->status);

$rHp = gtemplate_rest_submit_form(new FakeRestRequest($baseForm + ['website_url' => 'http://spam.invalid']));
$check('POST /form/submit honeypot still lies 200 before CSRF', $rHp->status === 200);

$baseContact = [
    'name' => 'Jane Doe',
    'email' => 'jane@example.test',
    'subject' => 'Question',
    'message' => 'Hello, this is a legitimate test message.',
    '_form_load_time' => time() - 10,
    '_js_challenge' => 'gcore_test123',
];

$c1 = gtemplate_rest_submit_contact_form(new FakeRestRequest($baseContact));
$check('POST /contact/submit without token -> 403 invalid_csrf', $c1->status === 403 && ($c1->data['code'] ?? '') === 'invalid_csrf');

$c2 = gtemplate_rest_submit_contact_form(new FakeRestRequest($baseContact + ['_csrf_token' => 'wrong']));
$check('POST /contact/submit with wrong token -> 403 invalid_csrf', $c2->status === 403 && ($c2->data['code'] ?? '') === 'invalid_csrf');

$c3 = gtemplate_rest_submit_contact_form(new FakeRestRequest(array_merge($baseContact, ['message' => 'short']), ['x_csrf_token' => $tok]));
$check('POST /contact/submit with valid X-CSRF-Token passes CSRF (hits length validation=400)', $c3->status === 400, 'status=' . $c3->status);

echo "gTemplate CSRF: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
