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

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

/**
 * Monthly report for maintenance customers (#199, first part): the content
 * as a plain array and the PDF from it. For now only test data and a
 * preview in the setup; nothing is stored with the customer and nothing is
 * sent.
 *
 * Report array:
 *   year, month    the month reported on
 *   availability   null (not measured) or array(percent, outages => list of array(date, minutes, note))
 *   updates        list of array(date, label, system)
 *   backups        list of array(date, label, ok, note)
 *   tickets        list of array(ref, subject, closed)
 *   test           true: test data, the PDF carries a watermark
 */
class WerkbankReport
{
	/** @var DoliDB */
	private $db;

	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Test data for one month, the same on every call (dates inside the month).
	 *
	 * @param int $year  Year
	 * @param int $month Month 1-12
	 * @return array<string,mixed>
	 */
	public static function sample($year, $month)
	{
		$year = (int) $year;
		$month = max(1, min(12, (int) $month));
		$last = (int) date('t', dol_mktime(12, 0, 0, $month, 1, $year));
		$ticket = function ($number) use ($year, $month) {
			return sprintf('TS%02d%02d-%04d', $year % 100, $month, $number);
		};
		$day = function ($day, $hour = 21, $minute = 0) use ($year, $month, $last) {
			return dol_mktime($hour, $minute, 0, $month, min($day, $last), $year);
		};
		return array(
			'year' => $year,
			'month' => $month,
			'test' => true,
			'availability' => array(
				'percent' => 99.95,
				'outages' => array(
					array('date' => $day(17, 3, 12), 'minutes' => 22, 'note' => 'Website nicht erreichbar: Wartung beim Anbieter'),
				),
			),
			'updates' => array(
				array('date' => $day(3), 'label' => 'WordPress 6.9.1', 'system' => 'Website www.muster-gmbh.example'),
				array('date' => $day(3, 21, 20), 'label' => '4 Plugins aktualisiert', 'system' => 'Website www.muster-gmbh.example'),
				array('date' => $day(10), 'label' => 'Windows-Updates (Sicherheitsupdate des Monats)', 'system' => '3 Arbeitsplätze'),
				array('date' => $day(10, 22, 15), 'label' => 'Firmware 7.62', 'system' => 'Router im Büro'),
				array('date' => $day(24), 'label' => 'Virenschutz: neue Programmversion', 'system' => '3 Arbeitsplätze'),
			),
			'backups' => array(
				array('date' => $day(1, 8), 'label' => 'Sicherung der Website beim Anbieter', 'ok' => true, 'note' => 'Wiederherstellung einer Testdatei geprüft'),
				array('date' => $day(8, 8), 'label' => 'Sicherung der Arbeitsplätze auf das NAS', 'ok' => true, 'note' => ''),
				array('date' => $day(15, 8), 'label' => 'Sicherung der Arbeitsplätze auf das NAS', 'ok' => false, 'note' => 'Ein Arbeitsplatz war seit 9 Tagen nicht gesichert; behoben und nachgeholt'),
				array('date' => $day(22, 8), 'label' => 'Sicherung der Arbeitsplätze auf das NAS', 'ok' => true, 'note' => ''),
			),
			'tickets' => array(
				array('ref' => $ticket(4), 'subject' => 'Drucker im Büro druckt nicht mehr', 'closed' => $day(5, 10)),
				array('ref' => $ticket(9), 'subject' => 'Neue E-Mail-Adresse für eine Mitarbeiterin', 'closed' => $day(12, 14)),
				array('ref' => $ticket(13), 'subject' => 'Öffnungszeiten auf der Website geändert', 'closed' => $day(26, 9)),
			),
		);
	}

	/**
	 * A customer to show when none is chosen: only in memory, never saved.
	 *
	 * @param DoliDB $db Database
	 * @return Societe
	 */
	public static function sampleCustomer($db)
	{
		$customer = new Societe($db);
		$customer->id = 0;
		$customer->name = 'Muster GmbH';
		$customer->code_client = 'CU2611-00001';
		$customer->address = 'Musterstraße 1';
		$customer->zip = '1010';
		$customer->town = 'Wien';
		$customer->array_options = array('options_ittab_du' => 0);
		return $customer;
	}

	/**
	 * Write the report of a customer as PDF.
	 *
	 * @param Societe             $customer Customer
	 * @param array<string,mixed> $report   See the class comment
	 * @param string              $target   Path of the PDF
	 * @return bool
	 */
	public function write($customer, array $report, $target)
	{
		global $langs;
		require_once __DIR__.'/werkbankbuilder.report.class.php';
		require_once __DIR__.'/werkbankrenderer.class.php';
		$langs->loadLangs(array('main', 'ittabelanderpdf@ittabelanderpdf'));
		if (!is_dir(dirname($target)) && dol_mkdir(dirname($target)) < 0) {
			$this->error = $langs->transnoentities('ErrorCanNotCreateDir', dirname($target));
			return false;
		}
		try {
			$builder = new WerkbankBuilderReport($this->db, $customer, $langs, $report);
			$renderer = new WerkbankRenderer(pdf_getInstance(array(WerkbankRenderer::PAGE_W, WerkbankRenderer::PAGE_H)), $langs);
			$renderer->render($builder->build(), $target);
		} catch (Throwable $exception) {
			dol_syslog('ittabelanderpdf: '.$exception->getMessage().' in '.$exception->getFile().':'.$exception->getLine(), LOG_ERR);
			$this->error = $exception->getMessage();
			return false;
		}
		dolChmod($target);
		return true;
	}
}
