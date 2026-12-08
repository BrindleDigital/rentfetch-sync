'use strict';

// Run with node tests/test-lead-source.js in a local WordPress install.
// Exercises real PHP cookie headers, the frontend script, WP sanitization and Yardi JSON.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');
const root = path.resolve(__dirname, '..');
const wpRoot = process.env.WP_ROOT || path.resolve(root, '../../..');
const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'rentfetch-lead-source-'));
const fixture = path.join(temporary, 'request.php');

fs.writeFileSync(fixture, `<?php
define('ABSPATH', getenv('WP_ROOT') . '/');
function add_action() {}
function apply_filters($hook, $value) { return $value; }
function is_utf8_charset() { return true; }
function wp_is_valid_utf8($value) { return preg_match('//u', $value) === 1; }
function is_ssl() { return true; }
require ABSPATH . 'wp-includes/formatting.php';
require getenv('PLUGIN_ROOT') . '/lib/forms/lead-source-set-cookie.php';
require getenv('PLUGIN_ROOT') . '/lib/api/yardi/v2/send-leads-yardi-v2.php';
function rfs_get_yardi_bearer_token() { return 'test'; }
function rfs_get_credentials() { return array('yardi' => array('apikey' => 'test', 'company_code' => 'test', 'vendor' => 'test')); }
function wp_json_encode($data) { return json_encode($data); }
function wp_remote_post($url, $args) { $GLOBALS['payload'] = json_decode($args['body'], true); return array(); }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_body($response) { return '{}'; }
if (isset($_POST['rentfetch_lead_source'])) {
    $source = sanitize_textarea_field($_POST['rentfetch_lead_source']);
    rentfetch_send_lead_to_yardi(array('lead_source' => $source), 'yardi', 'test');
    echo json_encode($GLOBALS['payload']);
} else {
    rfs_set_lead_source_cookie();
    echo json_encode($_COOKIE);
}
`);

function request(query, body = '', cookie = '') {
	const response = execFileSync(process.env.PHP_CGI || 'php-cgi', [], {
		input: body,
		env: { ...process.env, WP_ROOT: wpRoot, PLUGIN_ROOT: root,
			REDIRECT_STATUS: '1', SCRIPT_FILENAME: fixture, QUERY_STRING: query,
			REQUEST_METHOD: body ? 'POST' : 'GET', CONTENT_TYPE: 'application/x-www-form-urlencoded',
			CONTENT_LENGTH: String(Buffer.byteLength(body)), HTTP_COOKIE: cookie },
		encoding: 'utf8',
	});
	const [headers, json] = response.split(/\r?\n\r?\n/);
	return { headers, data: JSON.parse(json) };
}

const script = fs.readFileSync(path.join(root, 'assets/js/rentfetch-form-populate-lead-source.js'), 'utf8');
function hiddenField(cookie, search = '', shortcode = '') {
	let value;
	const field = { length: 1, val(v) { value = v; return this; }, attr() { return this; } };
	const empty = { length: 0, each() {}, on() {} };
	const document = { cookie };
	function jQuery(selector) {
		if (selector === document) return { ready(callback) { callback(jQuery); }, on() {} };
		return selector === '#rentfetch-form-lead_source' ? field : empty;
	}
	vm.runInNewContext(script, { jQuery, document, window: { location: { search } },
		URLSearchParams, setTimeout() {}, rentfetchFormAjax: { shortcode_lead_source: shortcode } });
	return value;
}

try {
	for (const query of ['Social%20Media', 'Social+Media', 'Google%20Ads', 'Search%2BDisplay', '393']) {
		const expected = new URLSearchParams('lead_source=' + query).get('lead_source');
		const response = request('lead_source=' + query);
		const cookie = response.headers.match(/Set-Cookie: ([^;\r\n]+)/i)[1];
		assert.equal(decodeURIComponent(cookie.split('=')[1]), expected, 'Cookie must be encoded exactly once');
		assert.equal(response.data.wordpress_rentfetch_lead_source, expected, 'Same-request PHP cookie');
		assert.equal(request('', '', cookie).data.wordpress_rentfetch_lead_source, expected, 'Subsequent PHP cookie');
		const value = hiddenField(cookie);
		assert.equal(value, expected, 'Contact page hidden field');
		assert.equal(hiddenField('', '?lead_source=' + query), expected, 'Direct query hidden field');
		const posted = request('', new URLSearchParams({ rentfetch_lead_source: value }).toString());
		assert.equal(posted.data.source, expected, 'Sanitized outgoing Yardi source');
	}
	assert.equal(hiddenField('wordpress_rentfetch_lead_source=Social%20Media', '?lead_source=Google+Ads'), 'Google Ads');
	assert.equal(hiddenField('', '', 'Social Media'), 'Social Media');
	console.log('Lead source cookie, field and Yardi payload tests passed.');
} finally {
	fs.rmSync(temporary, { recursive: true, force: true });
}
