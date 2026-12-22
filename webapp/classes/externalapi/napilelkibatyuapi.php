<?php

namespace ExternalApi;

https://github.com/szentjozsefhackathon/napi-lelki-batyu

class NapilelkibatyuApi extends \ExternalApi\ExternalApi {

    public $name = 'napilelkibatyu';
    public $apiUrl = "https://szentjozsefhackathon.github.io/napi-lelki-batyu/" ;    
	public $format = 'json';
	public $cache = "1 week"; //false or any time in strtotime() format
	public $testQuery = false;

	/** Ennél hosszabb időszaknak csak az eleje kap liturgikus napokat. */
	private const MAX_RANGE = '+1 year';

	function __construct()
	{
		$this->testQuery = date('Y-m-d') . ".json";
		parent::__construct();
	}

    function buildQuery() {
        global $config;
        $this->rawQuery = $this->query;        
    }
	
	function liturgicalDay($date = false) {
		if($date == false)
			$date = date('Y-m-d');
				
		$this->fetchApiData(date('Y'));
		
		if(!isset($this->jsonData->$date)) {
			//throw new \Exception("There is no data for date '$date' from napilelkibatyu.");
			return false;
		}
		
		return $this->extractDateInfo($date);
	}

	/**
	 * Get liturgical days for a date range
	 * @param string $from ISO 8601 datetime string (e.g., "2026-03-28T00:00:00")
	 * @param string $until ISO 8601 datetime string (e.g., "2026-04-03T23:59:00")
	 * @return array Associative array with dates as keys and liturgical info as values
	 */
	function getLiturgicalDaysInRange($from, $until) {
		// Parse ISO 8601 datetime strings to extract dates (YYYY-MM-DD)
		$fromDate = explode('T', $from)[0];
		$untilDate = explode('T', $until)[0];
		
		// Minden év egy külön, nagy fájl, ezért egyszerre legfeljebb egy évnyit adunk.
		$startTimestamp = strtotime($fromDate);
		$endTimestamp = min(strtotime($untilDate), strtotime(self::MAX_RANGE, $startTimestamp));

		$result = [];
		$loadedYear = null;
		for ($day = $startTimestamp; $day <= $endTimestamp; $day = strtotime('+1 day', $day)) {
			// Egyszerre csak egy év adata van a memóriában, ezért évváltáskor újat töltünk be.
			if (date('Y', $day) !== $loadedYear) {
				$loadedYear = date('Y', $day);
				$this->fetchApiData($loadedYear);
			}
			$dateStr = date('Y-m-d', $day);
			if (isset($this->jsonData->$dateStr)) {
				$result[$dateStr] = $this->extractDateInfo($dateStr);
			}
		}

		return $result;
	}

	function liturgicalAlert($date = false) {
		if($date == false)
			$date = date('Y-m-d');
				
		$nextDay = date('Y-m-d', strtotime($date . ' +1 day'));

		// Fetch API data
		$this->fetchApiData(date('Y'));
		
		if(!isset($this->jsonData->$date)) {
			//throw new \Exception("There is no data for date '$date' from napilelkibatyu.");
			return false;
		}

		// Extract information for current date and next day
		$dateInfo = $this->extractDateInfo($date);
		$nextDayInfo = $this->extractDateInfo($nextDay);

		// Check if we should render alert and return rendered output if yes
		return $this->renderAlertIfNeeded($date, $nextDay, $dateInfo, $nextDayInfo);
	}

	/**
	 * Fetch API data for the given year
	 * @param string $year
	 */
	private function fetchApiData($year) {
		$this->query = $year . ".json";
		// A run() a már meglévő címet nem cseréli le, ezért a második év is az elsőt töltötte be.
		$this->buildQuery();
		$this->run();
	}

	/**
	 * Extract liturgical information for a given date
	 * @param string $date
	 * @return array
	 */
	private function extractDateInfo($date) {
		$isSunday = date('N', strtotime($date)) == 7;
		$level = $this->jsonData->$date->celebration[0]->level;
		
		// use the last celebration entry instead of the first (index 0)
		$celebrations = $this->jsonData->$date->celebration;
		if (is_array($celebrations) && count($celebrations) > 0) {
			$lastCelebration = end($celebrations);
			$name = isset($lastCelebration->name) ? $lastCelebration->name : '';
		} else {
			$name = '';
		}
		
		return [
			'date' => $date,
			'name' => $name,
			'level' => $level,
			'isSunday' => $isSunday
		];
	}

	/**
	 * Check if alert should be rendered and render if conditions are met
	 * @param string $date
	 * @param string $nextDay
	 * @param array $dateInfo
	 * @param array $nextDayInfo
	 * @return bool|string
	 */
	private function renderAlertIfNeeded($date, $nextDay, $dateInfo, $nextDayInfo) {
		if($dateInfo['level'] <= 4 || $nextDayInfo['level'] <= 4) {
			return $this->renderAlert($dateInfo, $nextDayInfo);
		}
		return false;
	}

	/**
	 * Render the liturgical alert template
	 * @param array $dateInfo
	 * @param array $nextDayInfo
	 * @return string
	 */
	private function renderAlert($dateInfo, $nextDayInfo) {
		global $twig;
		return $twig->render('alert_liturgicalday.html',
			array(
				'date' => $dateInfo,
				'nextDay' => $nextDayInfo,
			));
	}
}

