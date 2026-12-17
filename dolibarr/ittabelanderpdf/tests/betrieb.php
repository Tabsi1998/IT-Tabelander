<?php
/*
 * System check and the texts outside the module, in the disposable
 * Dolibarr of scripts/dev_dolibarr.py (after "erinnerung"):
 *
 *   php betrieb.php run   system check items, rollout plan and apply with backup
 *
 * Never run against a real Dolibarr.
 */

require __DIR__.'/bootstrap.php';

$stage = $argv[1] ?? '';
$admin = rt_admin($db);
$user = $admin;
$GLOBALS['user'] = $admin;
$langs->setDefaultLang('de_DE');
$langs->loadLangs(array('main', 'ittabelanderpdf@ittabelanderpdf'));
if ($stage !== 'run') {
	rt_fail('unknown stage '.$stage);
}
dol_include_once('/ittabelanderpdf/class/werkbanksystemcheck.class.php');
dol_include_once('/ittabelanderpdf/class/werkbankrollout.class.php');

$checks = array();
$check = function ($name, $ok, $detail = '') use (&$checks) {
	$checks[] = array('check' => $name, 'ok' => (bool) $ok, 'detail' => $detail);
};

// 1. System check: every item, with a state and a way to fix it.
$system = new WerkbankSystemCheck($db);
$items = $system->run();
$keys = array_column($items, 'key');
$check('system check covers rights, cron, logo, templates, legal texts, rules, price list, collector, captcha',
	(bool) preg_grep('/^api/', $keys) && !array_diff(array('cron', 'logo', 'templates', 'legal', 'rules', 'pricelist', 'collector', 'captcha'), $keys), implode(',', $keys));
$check('every item has a state, an explanation and a link', !array_filter($items, function ($item) {
	return !in_array($item['state'], array('ok', 'warn', 'error'), true) || $item['detail'] === '' || $item['link'] === '';
}));
$api = array_values(array_filter($items, function ($item) {
	return strpos($item['key'], 'api') === 0;
}));
// Without a website user of its own (here: none without admin rights) the check says so; with one, it names the missing rights.
$check('the website user is checked', $api && in_array($api[0]['state'], array('ok', 'warn'), true) && $api[0]['detail'] !== '', $api ? $api[0]['detail'] : '');
// The website user (2.0.1): a maintenance user with an API key is no website user.
$apiItem = function () use ($system) {
	$found = array_values(array_filter($system->run(), function ($item) {
		return strpos($item['key'], 'api') === 0;
	}));
	return $found ? $found[0] : array('state' => '', 'title' => '', 'detail' => '');
};
rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = NULL WHERE admin = 0");
$made = array();
foreach (array('checkweb' => true, 'checkwartung' => false) as $login => $right) {
	$apiUser = new User($db);
	if ($apiUser->fetch(0, $login) <= 0) {
		$apiUser = new User($db);
		$apiUser->login = $login;
		$apiUser->lastname = 'Check '.$login;
		$apiUser->email = $login.'@example.invalid';
		if ($apiUser->create($admin) <= 0) {
			rt_fail('user '.$login.': '.$apiUser->error);
		}
	}
	rt_exec($db, "DELETE FROM ".MAIN_DB_PREFIX."user_rights WHERE fk_user = ".((int) $apiUser->id));
	if ($right) {
		$apiUser->addrights(75623003);
	}
	rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = 'checkkey".$login."' WHERE rowid = ".((int) $apiUser->id));
	$made[$login] = $apiUser;
}
rt_const($db, 'ITTABPDF_WEBSITE_USER', '0');
$item = $apiItem();
$check('the website user is the one API user with the customer area right, not the maintenance user',
	$system->websiteUser() === (int) $made['checkweb']->id && strpos($item['title'], 'checkweb') !== false && strpos($item['title'].$item['detail'], 'checkwartung') === false, $item['title']);
$made['checkwartung']->addrights(75623003);
$item = $apiItem();
$check('two candidates: a hint to choose, no user listed as the website user', $system->websiteUser() === 0 && $item['state'] === 'warn'
	&& strpos($item['detail'], 'checkweb') !== false && strpos($item['title'], 'checkweb') === false, $item['detail']);
rt_const($db, 'ITTABPDF_WEBSITE_USER', (string) $made['checkweb']->id);
$item = $apiItem();
$check('the chosen website user is checked', $system->websiteUser() === (int) $made['checkweb']->id && strpos($item['title'], 'checkweb') !== false, $item['title']);
rt_const($db, 'ITTABPDF_WEBSITE_USER', '0');
rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = NULL WHERE login IN ('checkweb', 'checkwartung')");
// The mail logo: the file is there; the public address cannot be reached from inside the container (like hairpin NAT): a hint, no warning.
$logo = array_values(array_filter($items, function ($item) {
	return $item['key'] === 'logo';
}));
$check('mail logo: there locally, the public address only as a hint', $logo && $logo[0]['state'] === 'ok' && strpos($logo[0]['detail'], 'maillogo.php') !== false, $logo ? $logo[0]['detail'] : '');
// A rule pointing to a document that does not exist is reported.
dol_include_once('/ittabelanderpdf/class/werkbankdocs.class.php');
$docs = new WerkbankDocs($db);
$bad = $docs->saveRule(0, array('label' => 'Gibt es nicht', 'slug' => 'gibt-es-nicht', 'action' => 'accept', 'customer_type' => '', 'products' => '', 'fk_category' => 0,
	'required' => 0, 'renew' => 0, 'position' => 99, 'active' => 1));
$rules = array_values(array_filter($system->run(), function ($item) {
	return $item['key'] === 'rules';
}));
$check('a rule without its document is reported', $rules && $rules[0]['state'] === 'warn' && strpos($rules[0]['detail'], 'Gibt es nicht') !== false);
rt_exec($db, "DELETE FROM ".MAIN_DB_PREFIX."ittabpdf_docrule WHERE rowid = ".((int) $bad));

// 2. Texts outside the module: plan, apply with backup, nothing for templates that do not exist.
rt_exec($db, "DELETE FROM ".MAIN_DB_PREFIX."c_email_templates WHERE label LIKE 'Mahnwesen - %'");
rt_exec($db, "INSERT INTO ".MAIN_DB_PREFIX."c_email_templates (entity, module, type_template, label, active, topic, content) VALUES (1, 'mahnwesen', 'facture_send', 'Mahnwesen - 1. Mahnung', 1, 'Alt', '<p>Alter Text</p>')");
rt_const($db, 'TICKET_MESSAGE_MAIL_INTRO', 'Alte Einleitung');
$plan = WerkbankRollout::plan($db, $mysoc);
$check('plan: the Mahnwesen template differs, missing ones are marked', $plan['tpl:mahnung-1']['found'] === 1 && $plan['tpl:mahnung-1']['current'] !== $plan['tpl:mahnung-1']['new']
	&& $plan['tpl:mahnung-2']['found'] === 0);
$check('the new Mahnwesen text keeps the marker and the plugin placeholders', strpos($plan['tpl:mahnung-1']['new'], WerkbankRollout::MARKER) !== false
	&& strpos($plan['tpl:mahnung-1']['new'], '{DUNNING_TOTAL}') !== false && strpos($plan['tpl:mahnung-1']['new'], '__ITTAB_LOGO__') > strpos($plan['tpl:mahnung-1']['new'], WerkbankRollout::MARKER));
$result = WerkbankRollout::apply($db, $mysoc, array('tpl:mahnung-1', 'tpl:mahnung-2', 'const:TICKET_MESSAGE_MAIL_INTRO'), $admin);
$backup = is_array($result) ? $conf->ittabelanderpdf->dir_output.'/rollout/'.$result['backup'] : '';
$saved = $backup !== '' && is_file($backup) ? json_decode((string) file_get_contents($backup), true) : array();
$check('apply: two texts written, the old ones in the backup', is_array($result) && $result['written'] === 2 && isset($saved['tpl:mahnung-1'])
	&& $saved['tpl:mahnung-1']['content'] === '<p>Alter Text</p>' && $saved['const:TICKET_MESSAGE_MAIL_INTRO']['content'] === 'Alte Einleitung', json_encode($result));
$check('the template and the introduction carry the new text', strpos((string) rt_value($db, "SELECT content FROM ".MAIN_DB_PREFIX."c_email_templates WHERE label = 'Mahnwesen - 1. Mahnung'"), WerkbankRollout::MARKER) !== false
	&& strpos(getDolGlobalString('TICKET_MESSAGE_MAIL_INTRO'), 'Guten Tag,') !== false);
$check('afterwards it is up to date', WerkbankRollout::plan($db, $mysoc)['tpl:mahnung-1']['current'] === WerkbankRollout::plan($db, $mysoc)['tpl:mahnung-1']['new']);
if (!function_exists('testSqlAndScriptInject')) {
	require_once DOL_DOCUMENT_ROOT.'/waf.inc.php';
}
$check('the texts pass the WAF', !testSqlAndScriptInject($plan['tpl:mahnung-1']['new'], 0) && !testSqlAndScriptInject(WerkbankRollout::ticketIntro(), 0));
rt_exec($db, "DELETE FROM ".MAIN_DB_PREFIX."c_email_templates WHERE label LIKE 'Mahnwesen - %'");

// 3. Setup checklist (#209): what is on, what is missing, ticks by hand.
dol_include_once('/ittabelanderpdf/class/werkbanksetupcheck.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
rt_modules(array('modTicket'));
$setup = new WerkbankSetupCheck($db);
$setupItem = function ($key) use ($setup) {
	foreach ($setup->automatic() as $item) {
		if ($item['key'] === $key) {
			return $item;
		}
	}
	return array('state' => '', 'title' => '', 'detail' => '', 'link' => '');
};
$items = $setup->automatic();
$keys = array_column($items, 'key');
$check('setup checklist covers modules, website user, API logins, extra fields, ticket, FAQ, legal texts, terms, customer area, cron',
	!array_diff(array('modules', 'apilogins', 'field-abholbereit', 'field-kundenbereich_gesperrt', 'ticket', 'faq', 'legal', 'terms', 'portal', 'cron'), $keys)
	&& (bool) preg_grep('/^api$/', $keys), implode(',', $keys));
$check('every setup item has a state, an explanation and a link', !array_filter($items, function ($item) {
	return !in_array($item['state'], array('ok', 'warn', 'error'), true) || $item['detail'] === '' || $item['link'] === '';
}));
$modules = $setupItem('modules');
$check('modules: state and the missing ones named', $modules['state'] === 'ok' ? strpos($modules['detail'], 'Alle') !== false : strpos($modules['detail'], 'Nicht eingeschaltet') !== false, $modules['detail']);

// Extra fields: missing is an error, a checkbox is fine, another type a warning.
$fieldRows = function () use ($db) {
	return (int) rt_value($db, "SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."extrafields WHERE (elementtype = 'ticket' AND name = 'abholbereit') OR (elementtype = 'societe' AND name = 'kundenbereich_gesperrt')");
};
$hadFields = $fieldRows();
$extra = new ExtraFields($db);
if ($hadFields === 0) {
	$check('extra field missing: an error with its code', $setupItem('field-abholbereit')['state'] === 'error' && strpos($setupItem('field-abholbereit')['detail'], 'abholbereit') !== false);
	$extra->addExtraField('abholbereit', 'Gerät abholbereit', 'boolean', 100, '', 'ticket');
	$extra->addExtraField('kundenbereich_gesperrt', 'Kundenbereich gesperrt', 'varchar', 100, '10', 'societe');
	$check('extra field as checkbox: fine', $setupItem('field-abholbereit')['state'] === 'ok', $setupItem('field-abholbereit')['detail']);
	$check('extra field of another type: a warning naming the type', $setupItem('field-kundenbereich_gesperrt')['state'] === 'warn'
		&& strpos($setupItem('field-kundenbereich_gesperrt')['detail'], 'varchar') !== false, $setupItem('field-kundenbereich_gesperrt')['detail']);
	$extra->delete('abholbereit', 'ticket');
	$extra->delete('kundenbereich_gesperrt', 'societe');
} else {
	$check('extra fields of the fixtures are checked', in_array($setupItem('field-abholbereit')['state'], array('ok', 'warn'), true));
}

// Ticket module: each missing setting named, all set is fine.
$saved = array();
foreach (array('TICKET_NOTIFICATION_EMAIL_TO', 'TICKET_NOTIFICATION_EMAIL_FROM', 'TICKET_ENABLE_PUBLIC_INTERFACE', 'TICKET_URL_PUBLIC_INTERFACE') as $const) {
	$saved[$const] = getDolGlobalString($const);
}
rt_const($db, 'TICKET_NOTIFICATION_EMAIL_TO', '');
rt_const($db, 'TICKET_NOTIFICATION_EMAIL_FROM', 'werkstatt@example.invalid');
rt_const($db, 'TICKET_ENABLE_PUBLIC_INTERFACE', '1');
rt_const($db, 'TICKET_URL_PUBLIC_INTERFACE', 'https://erp.example.invalid/public/ticket/');
$ticket = $setupItem('ticket');
$check('ticket: missing notification and a status URL not on the website are named', $ticket['state'] === 'warn'
	&& strpos($ticket['detail'], 'Werkstatt') !== false && strpos($ticket['detail'], '/status/') !== false && strpos($ticket['detail'], 'Absender') === false, $ticket['detail']);
rt_const($db, 'TICKET_NOTIFICATION_EMAIL_TO', 'werkstatt@example.invalid');
rt_const($db, 'TICKET_URL_PUBLIC_INTERFACE', 'https://www.example.invalid/status/');
$check('ticket: everything set is fine', $setupItem('ticket')['state'] === 'ok', $setupItem('ticket')['detail']);
foreach ($saved as $const => $value) {
	rt_const($db, $const, $value);
}

// API_LOGINS_*: must name the website user.
$savedLogins = array();
foreach (WerkbankSetupCheck::API_LOGINS as $const) {
	$savedLogins[$const] = getDolGlobalString($const);
	rt_const($db, $const, 'jemand');
}
rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = NULL WHERE admin = 0");
rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = 'checkkeycheckweb' WHERE login = 'checkweb'");
$logins = $setupItem('apilogins');
$check('API logins without the website user: a warning naming user and constants', $logins['state'] === 'warn'
	&& strpos($logins['detail'], 'checkweb') !== false && strpos($logins['detail'], 'API_LOGINS_ALLOWED_FOR_CONST_READ') !== false, $logins['detail']);
foreach (WerkbankSetupCheck::API_LOGINS as $const) {
	rt_const($db, $const, 'jemand, checkweb');
}
$check('API logins naming the website user: fine', $setupItem('apilogins')['state'] === 'ok', $setupItem('apilogins')['detail']);
rt_exec($db, "UPDATE ".MAIN_DB_PREFIX."user SET api_key = NULL WHERE login = 'checkweb'");
foreach ($savedLogins as $const => $value) {
	rt_const($db, $const, $value);
}

// Terms behind proposals: nothing chosen is a warning.
$savedTerms = array('ITTABPDF_APPEND_PROPAL' => getDolGlobalString('ITTABPDF_APPEND_PROPAL'), 'MAIN_PDF_ADD_TERMSOFSALE_PROPAL' => getDolGlobalString('MAIN_PDF_ADD_TERMSOFSALE_PROPAL'));
rt_const($db, 'ITTABPDF_APPEND_PROPAL', '');
rt_const($db, 'MAIN_PDF_ADD_TERMSOFSALE_PROPAL', '0');
$check('terms: no PDF behind proposals is a warning', $setupItem('terms')['state'] === 'warn', $setupItem('terms')['detail']);
foreach ($savedTerms as $const => $value) {
	rt_const($db, $const, $value);
}

// Ticks by hand: saved with date and user, unknown keys refused, undo.
rt_const($db, WerkbankSetupCheck::DONE_CONST, '');
$manual = $setup->manual();
$check('steps by hand: website, tests and later, nothing ticked yet', array_keys($manual) === array('website', 'tests', 'later')
	&& !array_filter(array_merge(...array_values($manual)), function ($step) {
		return $step['done'] !== null || $step['help'] === '';
	}));
$check('an unknown step is refused', !$setup->mark('Bogus', true, $admin) && !$setup->done());
$check('ticking saves date and user', $setup->mark('Label', true, $admin) && ($setup->done()['Label']['by'] ?? '') === 'admin'
	&& ($setup->done()['Label']['at'] ?? 0) > dol_now() - 60, getDolGlobalString(WerkbankSetupCheck::DONE_CONST));
$check('undo removes the tick, others stay', $setup->mark('Inquiry', true, $admin) && $setup->mark('Label', false, $admin)
	&& array_keys($setup->done()) === array('Inquiry'), getDolGlobalString(WerkbankSetupCheck::DONE_CONST));
rt_const($db, WerkbankSetupCheck::DONE_CONST, '');

$failed = array_values(array_filter($checks, function ($entry) {
	return !$entry['ok'];
}));
echo json_encode(array('checks' => $checks, 'failed' => count($failed))), "\n";
exit(0);
