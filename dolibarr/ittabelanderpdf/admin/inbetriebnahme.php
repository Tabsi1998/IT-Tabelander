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
 * Setup tab "Inbetriebnahme" (#209): what Dolibarr has switched on for the
 * website and what is missing (WerkbankSetupCheck), then the steps Dolibarr
 * cannot see, ticked off by hand.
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
dol_include_once('/ittabelanderpdf/lib/ittabelanderpdf.lib.php');
dol_include_once('/ittabelanderpdf/class/werkbanksetupcheck.class.php');

/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */

$langs->loadLangs(array('admin', 'ittabelanderpdf@ittabelanderpdf'));
if (!$user->admin) {
	accessforbidden();
}

$setup = new WerkbankSetupCheck($db);
$action = GETPOST('action', 'aZ09');
if ($action === 'tick' || $action === 'untick') {
	if ($setup->mark(GETPOST('step', 'aZ09'), $action === 'tick', $user)) {
		setEventMessages($langs->trans('SetupSaved'), null);
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'#manual');
	exit;
}

$items = $setup->automatic();
$manual = $setup->manual();
$open = count(array_filter($items, function ($item) {
	return $item['state'] !== 'ok';
}));
$total = count($items);
foreach ($manual as $steps) {
	foreach ($steps as $step) {
		$total++;
		$open += $step['done'] ? 0 : 1;
	}
}

llxHeader('', $langs->trans('WerkbankSetup'));
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans('WerkbankSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(ittabpdf_admin_prepare_head(), 'setupcheck', '', -1, '');

print '<div class="opacitymedium">'.$langs->trans('WerkbankSetupIntro').'</div><br>';
print '<div class="'.($open ? 'warning' : 'info').'" id="setup-summary">'.($open ? $langs->trans('WerkbankSetupSummaryOpen', $open, $total) : $langs->trans('WerkbankSetupSummaryOk', $total)).'</div>';

// 1. What Dolibarr can answer itself, in the order of the checklist.
$states = array('ok' => array('WerkbankSetupStateOk', 'status4'), 'warn' => array('WerkbankCheckStateWarn', 'status1'), 'error' => array('WerkbankCheckStateError', 'status8'));
print load_fiche_titre($langs->trans('WerkbankSetupAutoTitle'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('WerkbankCheckWhat').'</td><td class="center">'.$langs->trans('Status').'</td><td>'.$langs->trans('Description').'</td><td></td></tr>';
foreach ($items as $item) {
	print '<tr class="oddeven" id="setup-'.dol_escape_htmltag($item['key']).'"><td>'.dol_escape_htmltag($item['title']).'</td>';
	print '<td class="center">'.dolGetStatus($langs->trans($states[$item['state']][0]), '', '', $states[$item['state']][1], 5).'</td>';
	print '<td class="small">'.$item['detail'].'</td>';
	print '<td class="right nowraponall">'.($item['link'] !== '' ? '<a href="'.dol_escape_htmltag($item['link']).'">'.img_picto('', 'fa-external-link-alt', 'class="paddingright"').$langs->trans($item['state'] === 'ok' ? 'WerkbankHelpGo' : 'WerkbankCheckGo').'</a>' : '').'</td></tr>';
}
print '</table></div>';

// 2. Steps Dolibarr cannot see: ticked by hand.
print '<br><a id="manual"></a>'.load_fiche_titre($langs->trans('WerkbankSetupManualTitle'), '', '');
print '<div class="opacitymedium">'.$langs->trans('WerkbankSetupManualIntro').'</div>';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
foreach ($manual as $group => $steps) {
	print '<tr class="liste_titre"><td>'.$langs->trans('WerkbankSetupGroup_'.$group).'</td><td class="center">'.$langs->trans('Status').'</td><td>'.$langs->trans('Description').'</td><td></td></tr>';
	foreach ($steps as $step) {
		$done = $step['done'];
		print '<tr class="oddeven" id="setup-manual-'.dol_escape_htmltag(strtolower($step['key'])).'"><td>'.dol_escape_htmltag($step['title']).'</td>';
		print '<td class="center">'.dolGetStatus($langs->trans($done ? 'WerkbankSetupDone' : 'WerkbankSetupOpen'), '', '', $done ? 'status4' : ($group === 'later' ? 'status0' : 'status1'), 5).'</td>';
		print '<td class="small">'.$step['help'];
		if ($done) {
			print '<br><span class="opacitymedium">'.$langs->trans('WerkbankSetupDoneBy', dol_print_date($done['at'], '%d.%m.%Y'), dol_escape_htmltag($done['by'])).'</span>';
		}
		print '</td><td class="right nowraponall">';
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="'.($done ? 'untick' : 'tick').'">';
		print '<input type="hidden" name="step" value="'.dol_escape_htmltag($step['key']).'">';
		print '<input type="submit" class="button small'.($done ? ' button-cancel' : '').'" value="'.dol_escape_htmltag($langs->trans($done ? 'WerkbankSetupUntick' : 'WerkbankSetupTick')).'">';
		print '</form></td></tr>';
	}
}
print '</table></div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
