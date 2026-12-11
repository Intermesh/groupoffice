<?php
/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @copyright Copyright Intermesh
 * @version $Id: Calendar.php 22381 2018-02-16 10:02:56Z mschering $
 * @author Michael de Hart <mdhart@intermesh.nl>
 */
namespace go\modules\community\calendar\reports;


use go\core\util\DateTime;
use go\modules\community\calendar\model\CalendarEvent;
use go\modules\community\calendar\model\RecurrenceRule;


abstract class Calendar extends \go\core\util\PdfRenderer {
	const IMG_PATH = '../go/modules/community/calendar/reports/assets/';
	protected $fSizeLarge = 24;
	protected $fSizeMedium = 9;
	protected $fSizeSmall = 8;
	protected $rowHeight = 8;
	protected $leftCol = 24;
	protected $headerHeight = 41;
	protected $timeCol = 13; //Column width where time is rendered in day and week
	protected $footerY = 17;
	
	protected $leftMargin = 7;
	protected $eventLineColor = array(10,100,190);
	protected $lineStyle = array('width'=>0.1, 'color'=>array(120));
	protected $thickBorder = array('all'=>array('color'=>array(0),'width'=>0.3));
	protected $greyFill = array(235);
	
	protected $days_short = array();
	protected $days_long= array();
	protected $months_short= array();
	protected $months_long= array();
	
	public $calendarName;

	public \DateTimeInterface $day;
	public \DateTimeInterface $end;
	protected $currentDay;

	/**
	 * @var CalendarEvent[]
	 */
	protected $events = [];
	protected $early = [];
	protected $late = [];
	public int $firstWeekday;

	public function __construct($orientation = 'P', $unit = 'mm', $size = 'A4') {
		$this->defaultFont = go()->getSettings()->resolvePdfFont('helvetica');
		$this->firstWeekday = go()->getAuthState()->getUser(['firstWeekday'])->firstWeekday;
		parent::__construct($orientation, $unit, $size);

		$this->setCellPaddings(1,1,0,1);
		$this->days_long = go()->t("full_days");
		$this->months_short = go()->t("short_months");
		$this->months_long = go()->t("full_months");
		$this->days_short = go()->t("short_days");
		if(go()->getAuthState()->getUser()->firstWeekday==1) { // place sunday at the end
			$this->days_long[] = array_shift($this->days_long);
			$this->days_short[] = array_shift($this->days_short);
		}
	
		$this->SetMargins($this->leftMargin, 41);
		$this->SetFillColorArray($this->greyFill);
		$this->setPageUnit('mm');
		$this->SetDrawColor(0,0,0);
		$this->SetLineStyle($this->lineStyle);
		$this->SetAutoPageBreak(false, 10);
	}

	public function Footer()
	{
		$width = $this->getPageWidth() - $this->leftMargin * 2;
		$this->SetFont(null, '', $this->fSizeMedium);
		$this->SetY($this->getPageHeight() - $this->footerY);
		$x = $this->GetX();
		$y = $this->GetY();
		if (!empty($this->calendarName)) {
			$this->Cell($width, 5, $this->calendarName, 0, 0, 'L');
			$this->SetX($x);
			$this->Cell($width, 5, $this->GetPage(), 0, 0, 'C');
		} else if($this->calendars) {
			$currentX= $x;
			foreach($this->calendars as $calendar) {
				list($r, $g, $b) = sscanf($calendar['color'], "%02x%02x%02x");
				$this->SetFillColor($r, $g, $b);
				$textWidth = $this->GetStringWidth($calendar['name']);
				$this->Rect($currentX, $y+1, 1, 3.2, 'F');
				// move right for text
				$this->SetX($currentX + 1.5);
				$this->Cell($textWidth, 5, $calendar['name'], 0, 0, 'L');
				$currentX += 3 + $textWidth + 4;
			}
		}
		$this->SetX($x);
		$this->Cell($width, 5, (new DateTime())->toUserFormat(true), 0,0,'R');
	}

	public function setEvents(array $events) : void {
		$start = $this->day;
		$this->early = [];
		$this->late = [];
		$this->events = [];
		foreach($events as $event) {
			if($event->isRecurring()) {
				foreach(RecurrenceRule::expand($event, $start->format('Y-m-d'), $this->end->format('Y-m-d')) as $instance) {
					// The details of private events of others must not be printed. Also for each instance, because
					// recurrence overrides may set the title again.
					$instance->hidePrivateDetails();
					$this->add($instance->start(false, go()->getAuthState()->getUser()->timezone)->format('Y-m-d\TH:i:s').'-'.$event->id, $instance);
				}
			} else {
				$event->hidePrivateDetails();
				$this->add($event->start(false, go()->getAuthState()->getUser()->timezone)->format('Y-m-d\TH:i:s').'-'.$event->id, $event);
			}
		}

		ksort($this->events);

	}

	protected function add($key, $instance) {
		$this->events[$key] = $instance;
	}


	/**
	 * @param int $year
	 * @param int $month
	 * @return void
	 */
	public function getStartEndOfMonth(int $month, int $year): array
	{


		$first = (new DateTime())->setDate($year, $month, 1)->setTime(0, 0, 0);
		$last = (clone $first)->modify('last day of this month')->setTime(23, 59, 59);

		// Expand to complete weeks, based on the user's first day of the week (0 = Sunday, 1 = Monday)
		$lastWeekday = ($this->firstWeekday + 6) % 7;
		$daysBack = ((int)$first->format('w') - $this->firstWeekday + 7) % 7;
		$daysForward = ($lastWeekday - (int)$last->format('w') + 7) % 7;

		return [$first->modify("-$daysBack days"), $last->modify("+$daysForward days")];
	}

	public function drawCalendar(int $month, int $year, $x=100, $y=null, $w=35, $h=27) {

		if($y)
			$this->SetY($y);

		$dates = $this->getStartEndOfMonth($month, $year);
		
		$firstDay = $dates[0];
		$lastDay = $dates[1];
		
		$this->SetFont(null,'',7);
		$this->SetLeftMargin($x);
		$this->Cell($w,$h/8, $this->months_long[$month] . " " . $year,0,1, 'C');

		for($d=0;$d<7;$d++) {
			$this->Cell($w/7,$h/8,$this->days_short[$d], 0,0,'R');
		}
		
		$this->Ln();
		$this->Line($this->GetX(), $this->GetY(), $this->GetX()+$w, $this->GetY(),['width'=>0.1]);

		$firstWeekDay = $this->wd($firstDay->format('w'));
		$date = clone $firstDay;
		$weekDay = 0;
		while($date < $lastDay) {

			if($date->format('m') != $month) {
				$this->setTextColor(180);
			} else {
				$this->setDefaultTextColor();
			}

			$this->Cell($w/7,$h/8,$date->format('j') , 0,0,'R');
			$date->modify('+1 day');
			$weekDay++;
			if($weekDay== 7) {
				$this->Ln();
				$weekDay = 0;
			}
		}
		$this->setDefaultTextColor();
//		for($r=0;$r<6;$r++){
//			for($c=0;$c<7;$c++){ //toggle weekday
////				if($firstWeekDay == $c && $day==='')
////					$day=1;
//				$this->Cell($w/7,$h/8,$day , 0,0,'R');
////				if(!empty($day))
////					$day++;
////				if($day > $lastDay->format('d'))
////					$day=null;
//			}
//			$this->Ln();
//		}
		$this->SetLeftMargin($this->leftMargin);
	}
	
	/**
	 * Draws the left column with hours
	 */
	public function drawTime($hour) {
		$left = $this->timeCol;
		
		$x = $this->GetX();
				///$this->Cell($left, $this->rowHeight*2, '00', 1, 0, 'R', true, '',0,false,'T','T');
		$this->Cell($left, $this->rowHeight*2, '', 1, 0, '', true);
		$x = $this->GetX();
		//$x2 = $this->GetX();
		//$this->SetX($x);

		$this->SetFont(null, 'B', $this->defaultFontSize+5);
		$this->SetX($this->leftMargin-6);
		$this->MultiCell($this->timeCol+2, 10, $hour, 0, 'R',false,0);
		$this->SetFont(null, '', $this->defaultFontSize);
		$this->SetX($left+$this->leftMargin-5);
		$this->MultiCell($this->leftMargin, 10,'00',0,'L',false,0);

		$this->SetX($x);
	}
	
	public function drawEvent($startx, $colWidth, CalendarEvent $event, $topPadding=-1) {
		$o = $this->eventOptions[$event->id.'-'.$this->currentDay];

		$length = ($o['endM'] - $o['startM']) / 15;
		$start = $o['startM']  / 15 - 12; //padding
		$x = $o['pos'] * $colWidth / $o['lanes'];
		$x+=$startx;
		$width = $colWidth / $o['lanes'];

		//$this->SetXY(25 +$x,($this->rowHeight / 2) * $start);
		//$this->Cell($width - 0.3, ($this->rowHeight / 2) * $length, '', 1, 1, 'L', true);
		$mx =  $this->leftMargin+$this->timeCol+$x;
		$my = ($this->rowHeight / 2) * $start + $topPadding;
		$this->SetXY($mx,$my);
		$this->EventCell('<b>'.$event->title."</b><br>".$event->location, $width, ($this->rowHeight / 2) * $length);
		
		$iconY = $this->GetY()+($this->rowHeight / 2) * $length-4;
		//Draw the icons
		$icons=4;
		if($event->isRecurring()) {
			$this->Image(self::IMG_PATH.'recuring.png',$this->GetX()-$icons,$iconY , 3,3, 'PNG');// refresh;
			$icons+=4;
		}
//		if($event->isException()) {
//			$this->Image('modules/calendar/themes/Default/images/pdf/exception.png',$this->GetX()-$icons, $iconY, 3,3, 'PNG'); //exception
//			$icons+=4;
//		}
		if(!empty($event->links)) {
			$this->Image(self::IMG_PATH.'paperclip.png',$this->GetX()-$icons, $iconY, 3,3, 'PNG'); //paperclip
			$icons+=4;
		}
		if(!$event->useDefaultAlerts) {
			$this->Image(self::IMG_PATH.'reminder.png',$this->GetX()-$icons, $iconY, 3,3, 'PNG');//bell
		}
		if($event->isPrivate()) {
			$this->Image(self::IMG_PATH.'private.png',$this->GetX()-$icons, $iconY, 3,3, 'PNG'); //lock
		}
		
	}
	
	protected function EventCell($text, $width, $h, $x=null, $y=null) {
		if($x===null)
			$x=$this->GetX();
		if($y===null)
			$y=$this->GetY();
		$width = min($width,135-13);
		$this->Rect($x+0.3, $y, $width - 0.6, $h, 'DF',[],['color'=>255]);
		$this->StartTransform(); //will clip text in the Rectangle on the next line
		$this->Rect($x, $y, $width - 0.3, $h, 'CEO');
		$this->WriteHtmlCell($width - 0.3, $h,$x, $y, $text, 0,0,false,true,'L');
		$this->StopTransform();
	}
	
	/**
	 * Convert sundays to mondays
	 * @param int $wd 0 for sunday
	 * @return int 0 for monday
	 */
	protected function wd($wd) {
		if($this->firstWeekday==0)
			return $wd;
		if ($wd==0)
			return 6;
		else 
			return $wd-1;
	}
}
