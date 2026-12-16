<?php
/*
 * Monthly report for maintenance customers (#199), in the disposable
 * Dolibarr of scripts/dev_dolibarr.py (after "fixtures"):
 *
 *   php report.php run   test data, Sie and Du, an empty month, PDFs into /tmp/ittpdf-out; prints checks and ids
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

require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('/ittabelanderpdf/class/werkbankreport.class.php');
dol_include_once('/ittabelanderpdf/class/werkbankbuilder.report.class.php');

$checks = array();
$check = function ($name, $ok, $detail = '') use (&$checks) {
	$checks[] = array('check' => $name, 'ok' => (bool) $ok, 'detail' => $detail);
};
// Every text of a built document, to look for what it says.
$texts = function (array $doc) {
	$all = array($doc['title'], $doc['subtitle'], $doc['meta'], $doc['intro'], $doc['watermark']);
	foreach ($doc['blocks'] as $block) {
		if (isset($block['cap'])) {
			$all[] = $block['cap'];
		}
		foreach (isset($block['rows']) ? $block['rows'] : array() as $row) {
			$all[] = is_array($row) ? implode(' | ', array_map('strval', array_filter($row, 'is_scalar'))) : (string) $row;
		}
	}
	return implode("\n", $all);
};
$isPdf = function ($file) {
	return is_file($file) && strpos((string) file_get_contents($file, false, null, 0, 8), '%PDF-') === 0;
};

$firmId = (int) rt_value($db, "SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE email = 'office@musterfirma.example'");
$privateId = (int) rt_value($db, "SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE email = 'max@mustermann.example'");
if (!$firmId || !$privateId) {
	rt_fail('the fixtures leave the firm and the private customer');
}
$firm = new Societe($db);
$firm->fetch($firmId);
$private = new Societe($db);
$private->fetch($privateId);
@mkdir('/tmp/ittpdf-out', 0777, true);

// Test data: inside the month, the same on every call, also for short months.
$sample = WerkbankReport::sample(2026, 11);
$inMonth = true;
foreach (array('updates' => 'date', 'backups' => 'date', 'tickets' => 'closed') as $list => $key) {
	foreach ($sample[$list] as $entry) {
		$inMonth = $inMonth && dol_print_date($entry[$key], '%Y-%m', 'tzserver') === '2026-11';
	}
}
$check('test data lies inside the month', $inMonth);
$check('test data is the same on every call', WerkbankReport::sample(2026, 11) === $sample);
$february = WerkbankReport::sample(2027, 2);
$check('a short month keeps its dates inside it', dol_print_date(max(array_column($february['updates'], 'date')), '%Y-%m', 'tzserver') === '2027-02');
$check('ticket numbers follow the month', $sample['tickets'][0]['ref'] === 'TS2611-0004', $sample['tickets'][0]['ref']);

// Numbers.
$check('percent with a comma, no trailing zeros', WerkbankBuilderReport::percent(99.95) === '99,95 %' && WerkbankBuilderReport::percent(99) === '99 %'
	&& WerkbankBuilderReport::percent(99.5) === '99,5 %', WerkbankBuilderReport::percent(99));
$check('durations in minutes and hours', WerkbankBuilderReport::duration(22, $langs) === '22 Min.' && WerkbankBuilderReport::duration(65, $langs) === '1 Std. 5 Min.'
	&& WerkbankBuilderReport::duration(120, $langs) === '2 Std.', WerkbankBuilderReport::duration(65, $langs));

// Sie: the firm.
$builder = new WerkbankBuilderReport($db, $firm, $langs, $sample);
$doc = $builder->build();
$text = $texts($doc);
$check('a sheet titled Monatsbericht November 2026', $doc['layout'] === 'sheet' && $doc['title'] === 'Monatsbericht' && $doc['subtitle'] === 'November 2026', $doc['subtitle']);
$check('head names the customer from Dolibarr with code', strpos($doc['meta'], (string) $firm->name) === 0 && strpos($doc['meta'], (string) $firm->code_client) !== false, $doc['meta']);
$check('Sie for the firm', strpos($doc['intro'], 'Hier sehen Sie') === 0 && strpos($text, 'bei Ihnen oder Ihrem Anbieter') !== false, $doc['intro']);
$check('test data carries the watermark', $doc['watermark'] === 'Testdaten');
$check('every section is there', strpos($text, 'Auf einen Blick') !== false && strpos($text, "\nUpdates\n") !== false && strpos($text, 'Sicherungen geprüft') !== false
	&& strpos($text, 'Erreichbarkeit') !== false && strpos($text, 'Erledigte Anfragen') !== false && strpos($text, 'Gut zu wissen') !== false);
$check('at a glance counts', strpos($text, 'Erreichbarkeit | 99,95 %') !== false && strpos($text, 'Updates | 5') !== false
	&& strpos($text, 'Sicherungen | 3 von 4 in Ordnung') !== false && strpos($text, 'Erledigte Anfragen | 3') !== false, $text);
$check('failed backup says so with its note', strpos($text, 'Fehler') !== false && strpos($text, 'behoben und nachgeholt') !== false);
$check('outage with its duration and the target', strpos($text, '1, zusammen 22 Min.') !== false && strpos($text, '99 % (ohne Zusage)') !== false, $text);
$check('requests with number and date', strpos($text, 'TS2611-0009 · erledigt am 12.11.2026') !== false);
$check('file name per customer and month', basename($builder->outputFile()) === dol_sanitizeFileName($firm->code_client).'-monatsbericht-2026-11.pdf', $builder->outputFile());
$writer = new WerkbankReport($db);
$file = '/tmp/ittpdf-out/monatsbericht-sie.pdf';
$check('PDF for the firm', $writer->write($firm, $sample, $file) && $isPdf($file), $writer->error);
$check('nothing is filed with the customer', !is_file($builder->outputFile()));

// Du: the private customer.
$doc = (new WerkbankBuilderReport($db, $private, $langs, $sample))->build();
$check('Du for the private customer', strpos($doc['intro'], 'Hier siehst du') === 0 && strpos($texts($doc), 'bei dir oder deinem Anbieter') !== false, $doc['intro']);
$file = '/tmp/ittpdf-out/monatsbericht-du.pdf';
$check('PDF for the private customer', $writer->write($private, $sample, $file) && $isPdf($file), $writer->error);

// A month without anything and without monitoring.
$empty = array('year' => 2026, 'month' => 10, 'test' => false, 'availability' => null, 'updates' => array(), 'backups' => array(), 'tickets' => array());
$doc = (new WerkbankBuilderReport($db, $firm, $langs, $empty))->build();
$text = $texts($doc);
$check('an empty month says so in every section', strpos($text, 'keine Updates') !== false && strpos($text, 'keine Sicherung') !== false
	&& strpos($text, 'noch nicht gemessen') !== false && strpos($text, 'keine Anfragen') !== false && strpos($text, 'Erreichbarkeit | nicht gemessen') !== false
	&& strpos($text, '0 von 0 in Ordnung') !== false, $text);
$check('real data has no watermark', $doc['watermark'] === '');
$file = '/tmp/ittpdf-out/monatsbericht-leer.pdf';
$check('PDF of an empty month', $writer->write($firm, $empty, $file) && $isPdf($file), $writer->error);

// The sample customer when none is chosen: only in memory.
$before = (int) rt_value($db, "SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."societe");
$file = '/tmp/ittpdf-out/monatsbericht-beispielkunde.pdf';
$check('PDF for the sample customer, nothing saved', $writer->write(WerkbankReport::sampleCustomer($db), $sample, $file) && $isPdf($file)
	&& (int) rt_value($db, "SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."societe") === $before, $writer->error);

// Many entries flow onto a second page.
$long = $sample;
for ($i = 0; $i < 40; $i++) {
	$long['updates'][] = array('date' => $sample['updates'][0]['date'], 'label' => 'Update '.($i + 1), 'system' => 'Arbeitsplatz '.($i % 3 + 1));
}
$file = '/tmp/ittpdf-out/monatsbericht-lang.pdf';
$pages = $writer->write($firm, $long, $file) ? preg_match_all('#/Type\s*/Page[^s]#', (string) file_get_contents($file)) : 0;
$check('a long report goes onto more pages', $pages >= 2, (string) $pages);

$failed = array_values(array_filter($checks, function ($entry) {
	return !$entry['ok'];
}));
echo json_encode(array('checks' => $checks, 'failed' => count($failed), 'firm' => $firmId, 'private' => $privateId)), "\n";
exit(0);
