<?php
/*
 * IT-Tabelander PDF - Werkbank document layout for Dolibarr
 * Copyright (C) 2026 Fabian Tabelander
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Setup tab "Monatsbericht" (#199): the monthly report of a maintenance
 * customer as PDF preview with test data. The customer's name, code and
 * Sie/Du come from Dolibarr; nothing is stored and nothing is sent.
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formother.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('/ittabelanderpdf/lib/ittabelanderpdf.lib.php');
dol_include_once('/ittabelanderpdf/class/werkbankreport.class.php');

/** @var DoliDB $db */
/** @var Conf $conf */
/** @var Translate $langs */
/** @var User $user */

$langs->loadLangs(array('admin', 'companies', 'ittabelanderpdf@ittabelanderpdf'));
if (!$user->hasRight('societe', 'lire')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$socid = GETPOSTINT('socid');
$previous = dol_get_prev_month((int) dol_print_date(dol_now(), '%m'), (int) dol_print_date(dol_now(), '%Y'));
$month = GETPOSTINT('month') ?: (int) $previous['month'];
$year = GETPOSTINT('year') ?: (int) $previous['year'];
$month = max(1, min(12, $month));
$year = max(2000, min(2100, $year));

// The preview: written to the user's temp folder, shown, deleted.
if ($action === 'preview') {
	$customer = WerkbankReport::sampleCustomer($db);
	if ($socid > 0) {
		$customer = new Societe($db);
		if ($customer->fetch($socid) <= 0) {
			accessforbidden();
		}
		// Only third parties the user may see (sales representatives).
		restrictedArea($user, 'societe', $socid, '&societe');
	}
	$report = WerkbankReport::sample($year, $month);
	$temp = $conf->user->dir_temp.'/ittabpdf-monatsbericht-'.((int) $user->id).'.pdf';
	$writer = new WerkbankReport($db);
	if ($writer->write($customer, $report, $temp)) {
		top_httphead('application/pdf');
		header('Content-Disposition: inline; filename="monatsbericht-'.WerkbankBuilderReport::monthOf($report).'-testdaten.pdf"');
		readfile($temp);
		dol_delete_file($temp, 0, 1);
		exit;
	}
	setEventMessages($langs->trans('WerkbankReportFailed', $writer->error), null, 'errors');
}

$form = new Form($db);
$formother = new FormOther($db);
llxHeader('', $langs->trans('WerkbankSetupTabReport'));
print load_fiche_titre($langs->trans('WerkbankSetup'), '', 'title_setup');
print dol_get_fiche_head(ittabpdf_admin_prepare_head(), 'report', '', -1, '');

print '<div class="opacitymedium">'.$langs->trans('WerkbankReportSetupIntro').'</div><br>';
print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" target="_blank">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="preview">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('WerkbankReportPreview').'</td></tr>';
print '<tr class="oddeven"><td class="titlefield">'.$langs->trans('ThirdParty').'</td><td>'
	.$form->select_company($socid, 'socid', '(s.client:IN:1,3)', $langs->trans('WerkbankReportSampleCustomer'), 0, 0, array(), 0, 'minwidth300')
	.'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('Month').'</td><td>'.$formother->select_month($month, 'month', 0, 1).' '
	.$formother->selectyear($year, 'year', 0, 5, 1).'</td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('WerkbankReportShow')).'"></div>';
print '</form>';
print '<br><div class="info">'.$langs->trans('WerkbankReportNoSend').'</div>';

print dol_get_fiche_end();
llxFooter();
