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

require_once __DIR__.'/werkbankbuilder.class.php';

/**
 * Monthly report for a maintenance customer (Monatsbericht), one sheet:
 * at a glance, updates, backups checked, availability, requests done.
 * The object is the customer (Societe), the content a plain array
 * (WerkbankReport::sample() for now), so the source of the data can change
 * without touching the layout.
 */
class WerkbankBuilderReport extends WerkbankBuilder
{
	/** @var array<string,mixed> */
	private $report;

	/**
	 * @param DoliDB              $db     Database
	 * @param Societe             $object Customer
	 * @param Translate           $langs  Output language
	 * @param array<string,mixed> $report year, month, availability, updates, backups, tickets, test
	 */
	public function __construct($db, $object, $langs, array $report)
	{
		parent::__construct($db, $object, $langs);
		$this->report = $report;
	}

	/**
	 * @return string <customer folder>/<code>-monatsbericht-<YYYY-MM>.pdf (not written yet: preview only)
	 */
	public function outputFile()
	{
		global $conf;
		$name = dol_sanitizeFileName((string) ($this->object->code_client ?: $this->object->id));
		return $conf->societe->dir_output.'/'.((int) $this->object->id).'/'.$name.'-monatsbericht-'.self::monthOf($this->report).'.pdf';
	}

	/**
	 * @param array<string,mixed> $report Report
	 * @return string                     YYYY-MM
	 */
	public static function monthOf(array $report)
	{
		return sprintf('%04d-%02d', (int) $report['year'], (int) $report['month']);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function build()
	{
		$langs = $this->langs;
		$report = $this->report;
		$customer = $this->object;
		if (empty($customer->array_options) && !empty($customer->id)) {
			$customer->fetch_optionals();
		}
		$du = !empty($customer->array_options['options_ittab_du']);
		$suffix = $du ? 'Du' : '';
		$month = dol_print_date(dol_mktime(12, 0, 0, (int) $report['month'], 1, (int) $report['year']), '%B %Y', 'tzserver', $langs);

		$title = $langs->transnoentities('WerkbankReportTitle');
		$doc = $this->sheet($title, $title.' '.$month);
		$doc['subtitle'] = $month;
		$doc['pdf_title'] = $title.' '.$month.' '.$customer->name;
		$doc['keywords'] = $title.' '.$month.' '.$customer->name;
		$meta = array((string) $customer->name);
		if (!empty($customer->code_client) && !getDolGlobalString('MAIN_PDF_HIDE_CUSTOMER_CODE')) {
			$meta[] = $langs->transnoentities('WerkbankCustomerCode').' '.$customer->code_client;
		}
		$meta[] = $langs->transnoentities('WerkbankReportMade', dol_print_date(dol_now(), '%d.%m.%Y', 'tzuser', $langs));
		$doc['meta'] = implode(' · ', $meta);
		$doc['intro'] = dol_escape_htmltag($langs->transnoentities('WerkbankReportIntro'.$suffix, $month));
		if (!empty($report['test'])) {
			$doc['watermark'] = $langs->transnoentities('WerkbankReportTestMark');
		}

		$updates = $report['updates'];
		$backups = $report['backups'];
		$tickets = $report['tickets'];
		$availability = $report['availability'];
		$okBackups = count(array_filter($backups, function ($backup) {
			return !empty($backup['ok']);
		}));
		$none = $langs->transnoentities('WerkbankReportNone');

		$blocks = array(
			array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportGlance')),
			array('type' => 'fields', 'cols' => 4, 'rows' => array(
				array($langs->transnoentities('WerkbankReportAvailability'), $availability ? self::percent($availability['percent']) : $none),
				array($langs->transnoentities('WerkbankReportUpdates'), (string) count($updates)),
				array($langs->transnoentities('WerkbankReportBackupsShort'), $langs->transnoentities('WerkbankReportOf', $okBackups, count($backups))),
				array($langs->transnoentities('WerkbankReportTickets'), (string) count($tickets)),
			)),
		);

		$blocks[] = array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportUpdates'));
		$rows = array();
		foreach ($updates as $update) {
			$rows[] = self::check(1, $update['label'], '', (string) $update['system'], self::day($update['date']));
		}
		$blocks[] = $rows ? array('type' => 'checks', 'rows' => $rows) : array('type' => 'notices', 'rows' => array($langs->transnoentities('WerkbankReportNoUpdates')));

		$blocks[] = array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportBackups'));
		$rows = array();
		foreach ($backups as $backup) {
			$ok = !empty($backup['ok']);
			$rows[] = self::check($ok ? 1 : 0, $backup['label'], $langs->transnoentities($ok ? 'WerkbankReportBackupOk' : 'WerkbankReportBackupFailed'),
				(string) $backup['note'], self::day($backup['date']));
		}
		$blocks[] = $rows ? array('type' => 'checks', 'rows' => $rows) : array('type' => 'notices', 'rows' => array($langs->transnoentities('WerkbankReportNoBackups')));

		$blocks[] = array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportAvailability'));
		if ($availability) {
			$outages = $availability['outages'];
			$minutes = array_sum(array_column($outages, 'minutes'));
			$blocks[] = array('type' => 'fields', 'cols' => 3, 'rows' => array(
				array($langs->transnoentities('WerkbankReportMeasured'), self::percent($availability['percent'])),
				array($langs->transnoentities('WerkbankReportOutages'), $outages ? $langs->transnoentities('WerkbankReportOutageSum', count($outages), self::duration($minutes, $langs)) : $none),
				array($langs->transnoentities('WerkbankReportTarget'), $langs->transnoentities('WerkbankReportTargetValue', self::percent(99))),
			));
			$rows = array();
			foreach ($outages as $outage) {
				$rows[] = self::check(0, (string) $outage['note'], self::duration($outage['minutes'], $langs), '', dol_print_date($outage['date'], '%d.%m.%Y %H:%M', 'tzuser', $langs));
			}
			if ($rows) {
				$blocks[] = array('type' => 'checks', 'rows' => $rows);
			}
		} else {
			$blocks[] = array('type' => 'notices', 'rows' => array($langs->transnoentities('WerkbankReportNoMonitoring')));
		}

		$blocks[] = array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportTickets'));
		$rows = array();
		foreach ($tickets as $ticket) {
			$rows[] = self::check(1, $ticket['subject'], '', '', $ticket['ref'].' · '.$langs->transnoentities('WerkbankReportClosed', self::day($ticket['closed'])));
		}
		$blocks[] = $rows ? array('type' => 'checks', 'rows' => $rows) : array('type' => 'notices', 'rows' => array($langs->transnoentities('WerkbankReportNoTickets')));

		$blocks[] = array('type' => 'section', 'cap' => $langs->transnoentities('WerkbankReportNotes'));
		$blocks[] = array('type' => 'notices', 'rows' => array(
			$langs->transnoentities('WerkbankReportNoteWindow'),
			$langs->transnoentities('WerkbankReportNoteBackup'.$suffix),
			$langs->transnoentities('WerkbankReportNoteContact'.$suffix),
		));
		$doc['blocks'] = $blocks;
		return $doc;
	}

	/**
	 * @param int    $state 0 open/failed, 1 done
	 * @param string $label Text
	 * @param string $value Right column
	 * @param string $note  Line below
	 * @param string $meta  Small line (date)
	 * @return array<string,mixed> A row of the renderer's checks block
	 */
	private static function check($state, $label, $value, $note, $meta)
	{
		return array('state' => $state, 'label' => (string) $label, 'value' => (string) $value, 'note' => (string) $note, 'meta' => (string) $meta, 'required' => false);
	}

	/**
	 * @param int|string $date Timestamp
	 * @return string          TT.MM.JJJJ
	 */
	private static function day($date)
	{
		return dol_print_date((int) $date, '%d.%m.%Y', 'tzuser');
	}

	/**
	 * @param float|int|string $value Percent
	 * @return string                 "99,95 %"
	 */
	public static function percent($value)
	{
		return rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',').' %';
	}

	/**
	 * @param int|string $minutes Minutes
	 * @param Translate  $langs   Output language
	 * @return string             "22 Min." or "1 Std. 5 Min."
	 */
	public static function duration($minutes, $langs)
	{
		$minutes = max(0, (int) $minutes);
		if ($minutes < 60) {
			return $langs->transnoentities('WerkbankReportMinutes', $minutes);
		}
		$text = $langs->transnoentities('WerkbankReportHours', intdiv($minutes, 60));
		return $minutes % 60 ? $text.' '.$langs->transnoentities('WerkbankReportMinutes', $minutes % 60) : $text;
	}
}
