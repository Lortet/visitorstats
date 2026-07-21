<?php
/**
 * Plugin visitorstats
 * Affiche les stats du wiki
 * Auteur: Choimetg
 */
 
use dokuwiki\Extension\SyntaxPlugin;

class syntax_plugin_visitorstats extends SyntaxPlugin {
    private const TOP_TAG = 'visitorstatstop';
	
    public function getType() { return 'substition'; } // substitution = remplacer la balise par du contenu
    public function getPType() { return 'block'; }
	public function getSort() { return 200; } // priorité du plugin par rapport à d'autres
	    public function handle($match, $state, $pos, Doku_Handler $handler) {
            $prefixLength = strlen('{{' . self::TOP_TAG . '>');
	        $params = trim(substr($match, $prefixLength, -2)); // retirer {{visitorstatstop>...}}
			$parts = explode('#', $params);
			$period = $parts[0] ?? null;
	    	$numberOfPages = $parts[1] ?? null;
			$namespaces = $parts[2] ?? null;

	        return [
				'period' => $period,
				'numberOfPages' => $numberOfPages,
				'namespaces' => $this->parseNamespacesFilter($namespaces),
			];
	    }

	private $files = [];

	// reconnait la syntaxe utilisé par l'utilisateur
	public function connectTo($mode) {
        $this->Lexer->addSpecialPattern('{{visitorstatstop>.*?}}', $mode, 'plugin_visitorstats');
    }

	    public function render($mode, Doku_Renderer $renderer, $data) {
	        if ($mode === 'prosemirror' || $mode === 'metadata') return true;
	        if ($mode !== 'xhtml') return false;
			$renderer->doc .= $this->renderTopPagesWidget($data);
			return true;
	    }

		public function renderAdminDashboard(array $options = []) {
			$maxWindow = $this->getConfiguredMaxWindow();
			$window = $this->clampWindowToMax(
				$this->normalizeWindow($options['window'] ?? '30d'),
				$maxWindow
			);
			$limit = isset($options['limit']) ? (int)$options['limit'] : 15;
			if ($limit < 1) $limit = 15;
			if ($limit > 100) $limit = 100;

			$order = $this->normalizeAdminOrder($options['orderby'] ?? 'visits');
			$linkBuilder = function ($value) use ($limit, $order) {
				return $this->buildAdminUrl([
					'do' => 'admin',
					'page' => 'visitorstats',
					'vs_window' => $value,
					'vs_limit' => $limit,
					'vs_orderby' => $order,
				]);
			};

			$sortLinkBuilder = function ($sortOrder, $windowValue) use ($limit) {
				return $this->buildAdminUrl([
					'do' => 'admin',
					'page' => 'visitorstats',
					'vs_window' => $windowValue,
					'vs_limit' => $limit,
					'vs_orderby' => $sortOrder,
				]);
			};

			return $this->renderRangeDashboard([
				'window' => $window,
				'loadedWindow' => $maxWindow,
				'limit' => $limit,
				'order' => $order,
				'namespaces' => [],
				'scopeId' => 'visitorstats-admin',
				'chartIdSuffix' => 'admin',
				'syncCallbackName' => 'visitorstatsAdminSync',
				'persistUrl' => true,
				'renderControls' => true,
				'windowLinkBuilder' => $linkBuilder,
				'sortLinkBuilder' => $sortLinkBuilder,
			]);
		}

        private function renderTopPagesWidget(array $options = []) {
            $limit = isset($options['numberOfPages']) ? (int)$options['numberOfPages'] : 10;
            if ($limit < 1) $limit = 10;
            if ($limit > 100) $limit = 100;

            $maxWindow = $this->getConfiguredMaxWindow();
            $window = $this->clampWindowToMax(
                $this->normalizeWidgetWindow($options['period'] ?? '30d', '30d'),
                $maxWindow
            );
            $namespaces = is_array($options['namespaces'] ?? null) ? $options['namespaces'] : [];

            [$startDate, $endDate] = $this->resolveAdminDateRange($window);
            [$loadedStartDate, $loadedEndDate] = $this->resolveAdminDateRange($maxWindow);
            $months = $this->monthsBetweenDates($loadedStartDate, $loadedEndDate);
            $aggregates = $this->computeAggregatesForRange($months, $loadedStartDate, $loadedEndDate, $namespaces);
            $currentAggregates = $this->sliceAggregatesByDateRange($aggregates, $startDate, $endDate);
            $pageCounts = $this->finalizeRangePageCounts($currentAggregates['pageCounts'], 'visits');
            $periodLabel = $this->buildTopPagesPeriodLabel($window);

            $html = '<div class="visitorstats-top-pages">';
            $html .= '<p class="visitorstats-range-text"><strong>' . hsc(sprintf($this->getLang('top_pages_title'), $limit)) . '</strong> '
                . hsc(sprintf($this->getLang('top_pages_period'), $periodLabel))
                . '</p>';

            if (empty($pageCounts)) {
                $html .= '<p class="visitorstats-empty">' . hsc($this->getLang('top_pages_empty')) . '</p>';
                $html .= '</div>';
                return $html;
            }

            $html .= $this->renderTopPagesSimpleList($pageCounts, $limit);
            $html .= '</div>';
            return $html;
        }

        private function renderTopPagesSimpleList(array $pageCounts, int $limit): string
        {
            global $conf;

            if (empty($pageCounts)) {
                return '<p class="visitorstats-empty">' . hsc($this->getLang('top_pages_empty')) . '</p>';
            }

            $rows = array_slice($pageCounts, 0, $limit, true);
            $html = '<ol class="visitorstats-top-pages-list">';

            foreach ($rows as $pageId => $row) {
                $title = $this->resolveDisplayTitle((string)$pageId, (string)($conf['start'] ?? 'start'));
                $html .= '<li>';
                $html .= '<a href="' . hsc(wl((string)$pageId)) . '" target="_blank">';
                $html .= hsc($title);
                $html .= '</a>';
                $html .= ' <small>(' . (int)($row['total'] ?? 0) . ')</small>';
                $html .= '</li>';
            }

            $html .= '</ol>';
            return $html;
        }

        private function buildTopPagesPeriodLabel(string $window): string
        {
            $labels = [
                '1d' => '24h',
                '7d' => '1 semaine',
                '30d' => '1 mois',
                '90d' => '3 mois',
                '180d' => '180 jours',
                '6m' => '6 mois',
                '1y' => '1 an',
                'thisyear' => 'le début de l’année',
                'all' => 'toute la période',
            ];

            return $labels[$window] ?? $window;
        }

		private function renderRangeDashboard(array $options) {
			$requestedWindow = $this->normalizeWindow($options['window'] ?? '30d');
			$loadedWindow = $this->normalizeWindow($options['loadedWindow'] ?? $requestedWindow);
			$window = $this->clampWindowToMax(
				$requestedWindow,
				$loadedWindow
			);
			$limit = isset($options['limit']) ? (int)$options['limit'] : 15;
			if ($limit < 1) $limit = 15;
			if ($limit > 100) $limit = 100;
			$order = $this->normalizeAdminOrder($options['order'] ?? 'visits');
			$namespaces = is_array($options['namespaces'] ?? null) ? $options['namespaces'] : [];
			$scopeId = (string)($options['scopeId'] ?? 'visitorstats-admin');
			$chartIdSuffix = (string)($options['chartIdSuffix'] ?? $scopeId);
			$syncCallbackName = (string)($options['syncCallbackName'] ?? 'visitorstatsAdminSync');
			$persistUrl = !empty($options['persistUrl']);
			$renderControls = !empty($options['renderControls']);
			$windowLinkBuilder = $options['windowLinkBuilder'] ?? null;
			$sortLinkBuilder = $options['sortLinkBuilder'] ?? null;

			[$startDate, $endDate] = $this->resolveAdminDateRange($window);
			[$loadedStartDate, $loadedEndDate] = $this->resolveAdminDateRange($loadedWindow);
			$months = $this->monthsBetweenDates($loadedStartDate, $loadedEndDate);
			$aggregates = $this->computeAggregatesForRange($months, $loadedStartDate, $loadedEndDate, $namespaces);

			$html = '<div id="' . hsc($scopeId) . '" class="visitorstats-dashboard">';
			if ($renderControls) {
				$html .= $this->renderWindowControls($window, $this->filterAllowedWindows($loadedWindow), $windowLinkBuilder, $scopeId);
			}
			if (empty($aggregates['hasLogs'])) {
				$html .= $this->renderAdminEmptyState($window, $startDate, $endDate);
				$html .= '</div>';
				return $html;
			}

			$initialAggregates = $this->sliceAggregatesByDateRange($aggregates, $startDate, $endDate);
			$dailyStats = $this->finalizeDailyStats($initialAggregates['dailyStats']);
			$pageCounts = $this->finalizeRangePageCounts($initialAggregates['pageCounts'], $order);
			$summary = $this->buildRangeSummary($dailyStats, $pageCounts, $initialAggregates['sourcesStats']);
			$clientDataset = $this->buildAdminClientDataset($aggregates, $window, $loadedStartDate, $loadedEndDate);

			$html .= $this->renderAdminSummary($summary, $window, $startDate, $endDate);
			$html .= '<h2>Sources</h2>';
			$html .= $this->renderSourcesStats(
				$initialAggregates['sourcesStats'],
				$scopeId,
				$syncCallbackName,
				array_keys($this->aggregateSourceDetailsFromDaySourceStats($aggregates['daySourceStats'] ?? []))
			);
			$html .= '<h2>Pages les plus vues</h2>';
			$html .= $this->renderRangePagesTable($pageCounts, $limit, $order, $window, $scopeId . '_pages', $sortLinkBuilder);
			$html .= '<h2>Evolution</h2>';
			$html .= $this->renderAdminTrendContainer($chartIdSuffix);
			$html .= $this->renderAdminInteractiveScript($clientDataset, $order, $limit, $chartIdSuffix, $scopeId, $persistUrl, $syncCallbackName);
			$html .= '</div>';

			return $html;
		}

	private function normalizeWindow($window) {
		$window = strtolower(trim((string)$window));
		$allowed = ['1d', '7d', '30d', '90d', '180d', '6m', '1y', 'thisyear', 'all'];
		if (!in_array($window, $allowed, true)) {
			return '30d';
		}

		return $window;
	}

	private function getConfiguredMaxWindow() {
		$window = $this->normalizeWindow($this->getConf('max_log_window'));
		return $window === '180d' ? '6m' : $window;
	}

		private function resolveAdminDateRange($window) {
		$endDate = new DateTime('today');

		switch ($window) {
			case '1d':
			case '7d':
			case '30d':
			case '90d':
			case '180d':
				$days = (int)rtrim($window, 'd');
				$startDate = (clone $endDate)->sub(new DateInterval('P' . max(0, $days - 1) . 'D'));
				break;
			case '6m':
				$startDate = (clone $endDate)->sub(new DateInterval('P6M'));
				break;
			case '1y':
				$startDate = (clone $endDate)->sub(new DateInterval('P1Y'));
				break;
			case 'thisyear':
				$startDate = new DateTime(date('Y-01-01'));
				break;
			case 'all':
				$startDate = new DateTime('2000-01-01');
				break;
			default:
				$startDate = (clone $endDate)->sub(new DateInterval('P29D'));
				break;
		}

			return [$startDate, $endDate];
		}

		private function normalizeWidgetWindow($raw, $default = '30d') {
			$raw = trim(strtolower((string)$raw));
			if ($raw === '') return $default;
			if (ctype_digit($raw)) {
				$raw .= 'd';
			}
			if (preg_match('/^-(\d+)([dwmy])$/', $raw, $matches)) {
				$value = (int)$matches[1];
				$unit = $matches[2];
				if ($unit === 'd') return $value . 'd';
				if ($unit === 'm' && $value === 6) return '6m';
				if ($unit === 'y' && $value === 1) return '1y';
			}

			return $this->normalizeWindow($raw) ?: $default;
		}

		private function restrictWindowByRetention($window, $retentionWindow) {
			$window = $this->normalizeWindow($window);
			$retentionWindow = $this->normalizeWindow($retentionWindow);

			[$windowStart] = $this->resolveAdminDateRange($window);
			[$retentionStart] = $this->resolveAdminDateRange($retentionWindow);

			return $windowStart >= $retentionStart ? $window : $retentionWindow;
		}

		private function clampWindowToMax($window, $maxWindow) {
			return $this->restrictWindowByRetention($window, $maxWindow);
		}

	private function monthsBetweenDates(DateTime $startDate, DateTime $endDate) {
		$startYear = (int)$startDate->format('Y');
		$startMonth = (int)$startDate->format('n');
		$endYear = (int)$endDate->format('Y');
		$endMonth = (int)$endDate->format('n');

		$months = (($endYear - $startYear) * 12) + ($endMonth - $startMonth) + 1;
		return max(1, $months);
	}

	private function normalizeAdminOrder($order) {
		$order = strtolower(trim((string)$order));
		if (!in_array($order, ['visits', 'unique'], true)) {
			return 'visits';
		}

		return $order;
	}

		private function renderWindowControls($window, array $allowedWindows, ?callable $linkBuilder, $scopeId) {
			$setterName = 'visitorstatsSetWindow_' . preg_replace('/[^a-z0-9_]+/i', '_', (string)$scopeId);
			$buttons = [
				'1d' => '24h',
				'7d' => '1 semaine',
				'30d' => '1 mois',
			'90d' => '3 mois',
			'6m' => '6 mois',
				'1y' => '1 an',
				'thisyear' => 'Cette annee',
				'all' => 'Toute la periode',
			];

			$html = '<div class="visitorstats-admin-controls">';
			$html .= '<div class="visitorstats-admin-controls-row">';
			foreach ($allowedWindows as $value) {
				if (!isset($buttons[$value])) continue;
				$label = $buttons[$value];
				$url = $linkBuilder ? (string)$linkBuilder($value) : '#';
				$active = ($value === $window);
				$class = 'visitorstats-window-button' . ($active ? ' is-active' : '');
				$html .= '<button type="button" class="' . hsc($class) . '" data-vs-window="' . hsc($value) . '" data-vs-scope="' . hsc($scopeId) . '" data-vs-href="' . hsc($url) . '" onclick="console.log(\'[visitorstats] inline onclick\', {scopeId: ' . "'" . hsc($scopeId) . "'" . ', requestedWindow: this.getAttribute(\'data-vs-window\'), nextHref: this.getAttribute(\'data-vs-href\'), setterExists: typeof window[' . "'" . hsc($setterName) . "'" . ']===\'function\'}); return (typeof window[' . "'" . hsc($setterName) . "'" . ']===\'function\') ? window[' . "'" . hsc($setterName) . "'" . '](this.getAttribute(\'data-vs-window\'), this.getAttribute(\'data-vs-href\')) : false;">' . hsc($label) . '</button>';
			}
			$html .= '</div>';

		$html .= '</div>';

			return $html;
		}

		private function filterAllowedWindows($maxWindow) {
			$order = ['1d', '7d', '30d', '90d', '6m', '1y', 'thisyear', 'all'];
			$maxWindow = $this->normalizeWindow($maxWindow);
			$allowed = [];
			foreach ($order as $candidate) {
				if ($this->restrictWindowByRetention($candidate, $maxWindow) === $candidate) {
					$allowed[] = $candidate;
				}
			}
			return $allowed;
		}

	private function buildAdminUrl(array $params) {
		return DOKU_BASE . 'doku.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	private function renderAdminSummary($summary, $window, DateTime $startDate, DateTime $endDate) {
		$labels = [
			'1d' => 'Sur 1 jour',
			'7d' => 'Sur 7 jours',
			'30d' => 'Sur 30 jours',
			'90d' => 'Sur 90 jours',
			'180d' => 'Sur 180 jours',
			'6m' => 'Sur 6 mois',
			'1y' => 'Sur 1 an',
			'thisyear' => 'Depuis le debut de l\'annee',
			'all' => 'Sur toute la periode',
		];
		$title = $labels[$window] ?? 'Statistiques';

		$html = '<div class="visitorstats-admin-summary">';
		$html .= '<p data-vs-range-text class="visitorstats-range-text"><strong>' . hsc($title) . '</strong> du ' . hsc($startDate->format('d/m/Y')) . ' au ' . hsc($endDate->format('d/m/Y')) . '</p>';
		$html .= '<div class="visitorstats-kpi-grid">';
		$html .= $this->renderAdminKpiCard('Visites', (string)$summary['totalVisits'], 'totalVisits');
		$html .= $this->renderAdminKpiCard('Visiteurs uniques', (string)$summary['uniqueVisitors'], 'uniqueVisitors');
		$html .= $this->renderAdminKpiCard('Pages vues', (string)$summary['pageCount'], 'pageCount');
		$html .= $this->renderAdminKpiCard('Sources', (string)$summary['sourceCount'], 'sourceCount');
		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	private function renderAdminEmptyState($window, DateTime $startDate, DateTime $endDate) {
		$labels = [
			'1d' => 'Sur 24h',
			'7d' => 'Sur 1 semaine',
			'30d' => 'Sur 1 mois',
			'90d' => 'Sur 3 mois',
			'6m' => 'Sur 6 mois',
			'1y' => 'Sur 1 an',
			'thisyear' => 'Depuis le debut de l\'annee',
			'all' => 'Sur toute la periode',
		];
		$title = $labels[$window] ?? 'Statistiques';

		$html = '<div class="visitorstats-admin-summary">';
		$html .= '<p class="visitorstats-range-text"><strong>' . hsc($title) . '</strong> du ' . hsc($startDate->format('d/m/Y')) . ' au ' . hsc($endDate->format('d/m/Y')) . '</p>';
		$html .= '<p class="visitorstats-empty">Aucun log sur cette periode.</p>';
		$html .= '</div>';

		return $html;
	}

	private function renderAdminKpiCard($label, $value, $field = '') {
		$attr = $field !== '' ? ' data-vs-kpi="' . hsc($field) . '"' : '';
		return '<div class="visitorstats-kpi-card">'
			. '<div class="visitorstats-kpi-label">' . hsc($label) . '</div>'
			. '<div class="visitorstats-kpi-value"' . $attr . '>' . hsc($value) . '</div>'
			. '</div>';
	}

	private function buildRangeSummary($dailyStats, $pageCounts, $sourcesStats) {
		$totalVisits = 0;
		$totalUniqueVisitors = 0;
		foreach ($dailyStats as $stats) {
			$totalVisits += (int)($stats['totalVisits'] ?? 0);
			$uniqueVisitors = $stats['uniqueVisitors'] ?? 0;
			if (is_array($uniqueVisitors)) {
				$totalUniqueVisitors += count($uniqueVisitors);
			} else {
				$totalUniqueVisitors += (int)$uniqueVisitors;
			}
		}

		return [
			'totalVisits' => $totalVisits,
			'uniqueVisitors' => $totalUniqueVisitors,
			'pageCount' => count($pageCounts),
			'sourceCount' => count($sourcesStats),
		];
	}

		private function renderRangePagesTable($pageCounts, $limit, $order, $window, $tbodyId = '', ?callable $sortLinkBuilder = null) {
			global $conf;

			if (empty($pageCounts)) {
				return '<p>Aucune page vue sur cette période.</p>';
			}

			$pagesicon = plugin_load('helper', 'pagesicon');
			$rows = array_slice($pageCounts, 0, $limit, true);
			$visitsLabel = ($order === 'visits' ? '↓ ' : '') . 'Visites';
			$uniqueLabel = ($order === 'unique' ? '↓ ' : '') . 'Visiteurs uniques';
			$visitsHeader = hsc($visitsLabel);
			$uniqueHeader = hsc($uniqueLabel);
			if ($sortLinkBuilder) {
				$visitsHeader = '<a href="' . hsc((string)$sortLinkBuilder('visits', $window)) . '">' . hsc($visitsLabel) . '</a>';
				$uniqueHeader = '<a href="' . hsc((string)$sortLinkBuilder('unique', $window)) . '">' . hsc($uniqueLabel) . '</a>';
			}

			$html = '<table class="inline visitorstats-table">';
			$html .= '<thead><tr><th>Page</th><th>' . $visitsHeader . '</th><th>' . $uniqueHeader . '</th></tr></thead>';
			$html .= '<tbody' . ($tbodyId !== '' ? ' id="' . hsc($tbodyId) . '"' : '') . '>';
		foreach ($rows as $pageId => $row) {
			$title = $this->resolveDisplayTitle((string)$pageId, (string)($conf['start'] ?? 'start'));
			$iconHtml = $this->renderPageIconHtml($pagesicon, $pageId);
			$html .= '<tr>';
				$html .= '<td><a href="' . hsc(wl($pageId)) . '" target="_blank" class="visitorstats-page-link">' . $iconHtml . '<span><strong>' . hsc($title) . '</strong><br><small>' . hsc($pageId) . '</small></span></a></td>';
			$html .= '<td>' . (int)$row['total'] . '</td>';
			$html .= '<td>' . (int)$row['unique'] . '</td>';
			$html .= '</tr>';
		}
		$html .= '</tbody></table>';

			return $html;
		}

	private function renderAdminTrendContainer($chartIdSuffix = '') {
		$canvasId = 'dailyStatsChart' . ($chartIdSuffix !== '' ? '_' . preg_replace('/[^a-z0-9_]+/i', '_', $chartIdSuffix) : '');
		return '<script src="https://cdn.jsdelivr.net/npm/chart.js"></script><canvas id="' . hsc($canvasId) . '" width="600" height="300"></canvas>';
	}

	private function resolveDisplayTitle(string $pageId, string $startPage): string
	{
		$title = p_get_first_heading($pageId);
		if (!is_string($title) || trim($title) === '') {
			$title = noNS($pageId);
		}

		$title = trim((string)$title);
		$startPage = trim((string)$startPage);

		if ($title !== '' && $startPage !== '' && $title === $startPage) {
			$namespace = getNS($pageId);
			$folderName = noNS($namespace);
			if (is_string($folderName) && trim($folderName) !== '') {
				return trim($folderName);
			}
		}

		if ($title !== '') {
			return $title;
		}

		return $pageId;
	}

	private function renderPageIconHtml($pagesicon, $pageId) {
		if (!is_object($pagesicon) || !method_exists($pagesicon, 'getPageIconUrl')) {
			return '';
		}

		$namespace = getNS((string)$pageId);
		$pageName = noNS((string)$pageId);
		if ($pageName === '') {
			return '';
		}

		$mtime = null;
		$iconUrl = $pagesicon->getPageIconUrl($namespace, $pageName, 'smallorbig', ['width' => 24, 'height' => 24], $mtime, true);
		if (!is_string($iconUrl) || $iconUrl === '') {
			return '';
		}

		return '<img src="' . hsc($iconUrl) . '" alt="" class="visitorstats-page-icon">';
	}
	
	public function filterLogs($logs) {
		$ignoreAdmins = $this->getConf('ignore_admins');
		$ignoreIncomingLinks = explode(';', $this->getConf('ignore_incoming_links'));
		$ignoreNamespacesRegex = $this->getConf('ignore_namespaces');
		$incomingLinks = $this->getIncomingLinks($this->getConf('incoming_links')); // associe le nom de la source à son url

		$filteredLogs = [];
		foreach ($logs as $log) {
			if ($ignoreAdmins && $log['isAdmin']) {
				continue;
			}

			if (!empty($ignoreNamespacesRegex) && preg_match($ignoreNamespacesRegex, $log['ressource'])) {
				continue;
			}
			
			$src = $log['source'];
			if(!empty($src)) {
				if(isset($incomingLinks[$src])) {
					$log['sourceName'] = $src;
				}
				else {
					foreach ($incomingLinks as $sourceName => $patternsArray) {
						foreach ($patternsArray as $pattern) {
							if (preg_match($pattern, $src)) {
								$log['sourceName'] = $sourceName;	
								break 2;
							}
						}
					}
					if(empty($log['sourceName'])) {
						$log['sourceName'] = $src;
					}
				}
			}

			if (!empty($ignoreIncomingLinks) && !empty($log['sourceName']) && in_array($log['sourceName'], $ignoreIncomingLinks)) {
				continue;
			}

			$filteredLogs[] = $log;
		}
		
		return $filteredLogs;
	}

	public function convertPeriodToDate($period) {
		if (empty($period)) {
			return date('Y-m-d');
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period)) {
			return $period;
		}

		$now = new DateTime();
		preg_match_all('/-(\d+)([DMWY])/', $period, $matches, PREG_SET_ORDER);

		foreach ($matches as $match) {
			$value = $match[1];
			$unit = $match[2];

			switch ($unit) {
				case 'D': $interval = new DateInterval("P{$value}D"); break;
				case 'W': $interval = new DateInterval("P{$value}W"); break;
				case 'M': $interval = new DateInterval("P{$value}M"); break;
				case 'Y': $interval = new DateInterval("P{$value}Y"); break;
				default: continue 2;
			}

			$now->sub($interval);
		}

		return $now->format('Y-m-d');
	}

	private function computeDailyStats($logs) {
		$dailyStats = [];

		foreach ($logs as $log) {
			$date = substr($log['timestamp'], 0, 10);  // Date au format 'YYYY-MM-DD'
			$uid = $log['uid'];  // ID de l'utilisateur
			
			//$src = $log['source'];

			//initialise le tableau du jour, si il n'existe déjà pas
			if (!isset($dailyStats[$date])) {
				$dailyStats[$date] = [
					'totalVisits' => 0,
					'uniqueVisitors' => []
				];
			}

			$dailyStats[$date]['totalVisits']++;
			$dailyStats[$date]['uniqueVisitors'][$uid] = true;
		}

		foreach ($dailyStats as $date => &$data) {
			$data['uniqueVisitors'] = count($data['uniqueVisitors']);
		}
		
		ksort($dailyStats);
		return $dailyStats;
	}

	private function finalizeDailyStats($dailyStats) {
		foreach ($dailyStats as $date => &$data) {
			$data['uniqueVisitors'] = isset($data['uniqueVisitors']) && is_array($data['uniqueVisitors'])
				? count($data['uniqueVisitors'])
				: 0;
		}
		unset($data);

		ksort($dailyStats);
		return $dailyStats;
	}

	private function computeSources($logs) {
		$sourcesStats = [];
		foreach ($logs as $log) {
			$sourceName = $log['sourceName'] ?? '?';

			if (!isset($sourcesStats[$sourceName])) {
				$sourcesStats[$sourceName] = 0;
			}
			$sourcesStats[$sourceName]++;
		}

		return $sourcesStats;
	}
	
	// prends un jour en paramètre, renvoie les stats du jour, de sa semaine et de son mois
	private function computeStatsForDate($dailyStats, $referenceDate ) {
		try {
        	// Convertir la date en un objet DateTime
			$now = new DateTime($referenceDate);
		} catch (Exception $e) {
			throw new InvalidArgumentException("Date invalide : " . $referenceDate);
		}

		// Clés de la date
		$currentMonth = $now->format('Y-m');
		$currentWeek = $now->format('o-W'); // format ISO pour année + semaine
		$currentDay = $now->format('Y-m-d'); // jour au format YYYY-MM-DD

		// Initialisation des variables
		$dayStats = [
			'visits' => 0,
			'uniqueVisitors' => 0
		];

		$weekStats = [
			'totalVisits' => 0,
			'uniqueVisitors' => 0
		];

		$monthStats = [
			'totalVisits' => 0,
			'uniqueVisitors' => 0
		];

		// Parcours des logs pour calculer les stats
		foreach ($dailyStats as $dateStr => $stats) {
			$date = new DateTime($dateStr);

			// Stats pour le jour donné
			if ($dateStr === $currentDay) {
				$dayStats['totalVisits'] = $stats['totalVisits'];
				$dayStats['uniqueVisitors'] = $stats['uniqueVisitors'];
			}

			// Stats pour la semaine
			if ($date->format('o-W') === $currentWeek) {
				$weekStats['totalVisits'] += $stats['totalVisits'];
				$weekStats['uniqueVisitors'] += $stats['uniqueVisitors'];
			}

			// Stats pour le mois
			if ($date->format('Y-m') === $currentMonth) {
				$monthStats['totalVisits'] += $stats['totalVisits'];
				$monthStats['uniqueVisitors'] += $stats['uniqueVisitors'];
			}
		}
		return [	
			'day' => $dayStats,
			'week' => $weekStats,
			'month' => $monthStats
		];
	}

	private	function renderTabStats($stats,$currentDate) {
		$now = new DateTime();
		$date = new DateTime($currentDate);
		$htmlTab='
		<small>Generé le ' . $now->format('d/m/Y à H:i') . '</small>
		<style>
		.stats-table {
			width: 100%;
			max-width: 600px;
			margin: 30px auto;
			border-collapse: collapse;
			background: #fff;
			border: 1px solid #dee2e6;
			border-radius: 8px;
			overflow: hidden;
			box-shadow: 0 4px 8px rgba(0,0,0,0.05);
		}
		.stats-table caption {
			font-size: 1.3em;
			padding: 10px;
			font-weight: bold;
			background: #f8f9fa;
			color: #333;
		}
		.stats-table th, .stats-table td {
			padding: 12px 16px;
			text-align: center;
			border-bottom: 1px solid #eee;
		}
		.stats-table th {
			background-color: #f1f3f5;
			color: #333;
			font-weight: 600;
		}
		.stats-table tr:last-child td {
			border-bottom: none;
		}
		</style>

		<table class="stats-table">
			<caption>Statistiques du '.$date->format('d/m/Y').'</caption>
			<tr>
				<th>Période</th>
				<th>Nombre de visites</th>
				<th>Visiteurs différents</th>
			</tr>
			<tr>
				<td>'.$date->format('d/m/Y').'</td>
				<td>'.$stats['day']['totalVisits'].'</td>
				<td>'.$stats['day']['uniqueVisitors'].'</td>
			</tr>
			<tr>
				<td>Semaine '.$date->format('W').'</td>
				<td>'.$stats['week']['totalVisits'].'</td>
				<td>'.$stats['week']['uniqueVisitors'].'</td>
			</tr>
			<tr>
				<td>'.$date->format('F Y').'</td>
				<td>'.$stats['month']['totalVisits'].'</td>
				<td>'.$stats['month']['uniqueVisitors'].'</td>
			</tr>
		</table>';
		return $htmlTab;
	}
	
		private function renderSourcesStats($sourcesStats, $chartIdSuffix = '', $syncCallback = '', array $allLabels = []) {
			arsort($sourcesStats);
			if (empty($allLabels)) {
				$labels = array_keys($sourcesStats);
			} else {
				$labels = array_values(array_unique(array_map('strval', $allLabels)));
			}
			$totalVisits = array_map(static function ($label) use ($sourcesStats) {
				return (int)($sourcesStats[$label] ?? 0);
			}, $labels);
		$canvasId = 'sourceStatsChart' . ($chartIdSuffix !== '' ? '_' . preg_replace('/[^a-z0-9_]+/i', '_', $chartIdSuffix) : '');
		$tableId = 'sourceStatsTable' . ($chartIdSuffix !== '' ? '_' . preg_replace('/[^a-z0-9_]+/i', '_', $chartIdSuffix) : '');
		$storageKey = 'visitorstats:hiddenSources';

		ob_start();
		?>
		<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

		<canvas id="<?= hsc($canvasId) ?>" class="visitorstats-sources-canvas"></canvas>

		<script>
			(() => {
				if (typeof Chart === 'undefined') return;
				const sourceLabels = <?= json_encode(array_values($labels)) ?>;
				let sourceVisits = <?= json_encode(array_values($totalVisits)) ?>;
				const storageKey = <?= json_encode($storageKey) ?>;
				const syncCallbackName = <?= json_encode((string)$syncCallback) ?>;
				const updateSourcesCallbackName = syncCallbackName ? (syncCallbackName + 'UpdateSources') : '';
				const sourceVisibility = sourceLabels.reduce((acc, label) => {
					acc[label] = true;
					return acc;
			}, {});
			const canvas = document.getElementById(<?= json_encode($canvasId) ?>);
			if (!canvas) return;
			const ctx = canvas.getContext('2d');
			try {
				const hiddenSources = JSON.parse(localStorage.getItem(storageKey) || '[]');
				if (Array.isArray(hiddenSources)) {
					hiddenSources.forEach((label) => {
						if (Object.prototype.hasOwnProperty.call(sourceVisibility, label)) {
							sourceVisibility[label] = false;
						}
					});
				}
			} catch (e) {
				// Ignore invalid localStorage values.
			}
			const syncTable = (options = {}) => {
				const notify = options.notify !== false;
				window.visitorstatsAdminSourceStates = window.visitorstatsAdminSourceStates || {};
				window.visitorstatsAdminSourceStates[<?= json_encode($chartIdSuffix) ?>] = {...sourceVisibility};
				try {
					const hiddenSources = sourceLabels.filter((label) => !sourceVisibility[label]);
					localStorage.setItem(storageKey, JSON.stringify(hiddenSources));
				} catch (e) {
					// Ignore localStorage failures.
				}
					if (notify) {
						document.dispatchEvent(new CustomEvent('visitorstats:sources-visibility', {
							detail: {
								scopeId: <?= json_encode($chartIdSuffix) ?>,
								visibility: {...sourceVisibility}
							}
						}));
						if (syncCallbackName && typeof window[syncCallbackName] === 'function') {
							window[syncCallbackName]({...sourceVisibility});
						}
					}

				const table = document.getElementById(<?= json_encode($tableId) ?>);
				if (!table) return;
				let total = 0;
				sourceLabels.forEach((label, index) => {
					const row = table.querySelector('[data-source-index="' + index + '"]');
					if (!row) return;
					const visible = !!sourceVisibility[label];
					const visits = Number(sourceVisits[index] || 0);
					row.style.opacity = visible ? '1' : '0.45';
					row.style.textDecoration = visible ? 'none' : 'line-through';
					const countCell = row.querySelector('[data-source-count]');
					if (countCell) countCell.textContent = String(visits);
					if (visible) total += visits;
				});
				const totalCell = table.querySelector('[data-source-total]');
				if (totalCell) totalCell.textContent = String(total);
			};

			const chart = new Chart(ctx, {
				type: 'pie',
				data: {
					labels: sourceLabels,
					datasets: [
						{
							label: 'Sources',
							data: sourceVisits
						}
					]
				},
				options: {
					responsive: true,
					plugins: {
						legend: {
							onClick: (event, legendItem, legend) => {
								const chart = legend.chart;
								const label = sourceLabels[legendItem.index];
								sourceVisibility[label] = !sourceVisibility[label];
								chart.toggleDataVisibility(legendItem.index);
								chart.update();
								syncTable();
							}
						},
						title: {
							display: true,
							text: 'Source des visites'
						}
					}
				}
			});
			sourceLabels.forEach((label, index) => {
				if (!sourceVisibility[label]) {
					chart.toggleDataVisibility(index);
				}
			});
			chart.update();
				if (updateSourcesCallbackName) {
					window[updateSourcesCallbackName] = (sourceMap) => {
						sourceVisits = sourceLabels.map((label) => Number((sourceMap && sourceMap[label]) || 0));
						chart.data.datasets[0].data = sourceVisits;
						chart.update();
						syncTable({notify: false});
					};
				}
				syncTable();
			})();
		</script>
		<?php

		$html = ob_get_clean();
		$html .= '<div class="visitorstats-sources-wrap">';
		$html .= '<table id="' . hsc($tableId) . '" class="inline visitorstats-table sources">';
		$html .= '<thead><tr><th>Source</th><th>Visites</th></tr></thead><tbody>';

			$orderedLabels = $labels;
			$orderedCounts = $totalVisits;
		$total = 0;
		foreach ($orderedLabels as $index => $sourceName) {
			$count = (int)$orderedCounts[$index];
			$total += $count;
			$label = trim((string)$sourceName);
			if ($label === '') $label = '?';
				$html .= '<tr data-source-index="' . (int)$index . '">';
				$html .= '<td>' . hsc($label) . '</td>';
				$html .= '<td data-source-count>' . $count . '</td>';
				$html .= '</tr>';
			}

		$html .= '<tr>';
		$html .= '<th>Total</th>';
		$html .= '<th data-source-total>' . $total . '</th>';
		$html .= '</tr>';
		$html .= '</tbody></table>';
		$html .= '</div>';

		return $html;
	}

	private function renderDailyStatsChartFromData($dailyStats) {
		return $this->renderDailyStatsChartFromDataWithSuffix($dailyStats, '');
	}

		private function renderDailyStatsChartFromDataWithSuffix($dailyStats, $chartIdSuffix = '') {
		ksort($dailyStats);

		$labels = array_keys($dailyStats);
		$totalVisits = array_column($dailyStats, 'totalVisits');
		$uniqueVisitors = array_column($dailyStats, 'uniqueVisitors');
		$canvasId = 'dailyStatsChart' . ($chartIdSuffix !== '' ? '_' . preg_replace('/[^a-z0-9_]+/i', '_', $chartIdSuffix) : '');

		ob_start();
		?>
		<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

		<canvas id="<?= hsc($canvasId) ?>" width="600" height="300"></canvas>

		<script>
		(() => {
		if (typeof Chart === 'undefined') return;
		const labels = <?= json_encode($labels) ?>;
		const totalVisits = <?= json_encode($totalVisits) ?>;
		const uniqueVisitors = <?= json_encode($uniqueVisitors) ?>;

		const canvas = document.getElementById(<?= json_encode($canvasId) ?>);
		if (canvas) {
		const ctx = canvas.getContext('2d');

		new Chart(ctx, {
			type: 'line',
			data: {
				labels: labels,
				datasets: [
					{
						label: 'Visites totales',
						data: totalVisits,
						borderColor: 'blue',
						backgroundColor: 'rgba(0, 0, 255, 0.1)',
						fill: true,
						tension: 0.3
					},
					{
						label: 'Visiteurs uniques',
						data: uniqueVisitors,
						borderColor: 'green',
						backgroundColor: 'rgba(0, 255, 0, 0.1)',
						fill: true,
						tension: 0.3
					}
				]
			},
			options: {
				responsive: true,
				plugins: {
					title: {
						display: true,
						text: 'Évolution des visites par jour'
					}
				},
				scales: {
					y: {
						beginAtZero: true
					}
				}
			}
			});
			}
			})();
		</script>
		<?php
			return ob_get_clean();
		}

		private function sliceAggregatesByDateRange(array $aggregates, DateTime $startDate, DateTime $endDate) {
			$start = $startDate->format('Y-m-d');
			$end = $endDate->format('Y-m-d');

			$daySourceStats = [];
			$pageCounts = [];

			foreach (($aggregates['daySourceStats'] ?? []) as $date => $sourcesByDate) {
				if ($date < $start || $date > $end) continue;

				$daySourceStats[$date] = [];

				foreach ($sourcesByDate as $sourceName => $sourceDetailsForDay) {
					$visits = (int)($sourceDetailsForDay['visits'] ?? 0);
					$uids = $sourceDetailsForDay['uids'] ?? [];
					if (!is_array($uids)) $uids = [];

					$daySourceStats[$date][$sourceName] = [
						'visits' => $visits,
						'uids' => $uids,
					];
				}
			}

			foreach (($aggregates['pageCounts'] ?? []) as $pageId => $details) {
				$pageDays = [];
				$total = 0;
				$unique = [];
				foreach (($details['days'] ?? []) as $date => $sourcesByDate) {
					if ($date < $start || $date > $end) continue;

					$pageDays[$date] = [];
					foreach ($sourcesByDate as $sourceName => $sourceDetailsForDay) {
						$visits = (int)($sourceDetailsForDay['visits'] ?? 0);
						$uids = $sourceDetailsForDay['uids'] ?? [];
						if (!is_array($uids)) $uids = [];

						$pageDays[$date][$sourceName] = [
							'visits' => $visits,
							'uids' => $uids,
						];
						$total += $visits;
						foreach ($uids as $uid => $present) {
							$unique[$uid] = true;
						}
					}
				}

				if ($total < 1) continue;

				$pageCounts[$pageId] = [
					'total' => $total,
					'unique' => $unique,
					'days' => $pageDays,
				];
			}

			$derivedStats = $this->buildDailyStatsFromDaySourceStats($daySourceStats);

			return [
				'hasLogs' => !empty($derivedStats['dailyStats']),
				'dailyStats' => $derivedStats['dailyStats'],
				'sourcesStats' => $derivedStats['sourcesStats'],
				'daySourceStats' => $daySourceStats,
				'pageCounts' => $pageCounts,
			];
		}

		private function buildDailyStatsFromDaySourceStats(array $daySourceStats): array {
			$dailyStats = [];
			$sourcesStats = [];

			foreach ($daySourceStats as $date => $sourcesByDate) {
				if (!is_array($sourcesByDate)) continue;

				$dailyStats[$date] = [
					'totalVisits' => 0,
					'uniqueVisitors' => [],
				];

				foreach ($sourcesByDate as $sourceName => $details) {
					$visits = (int)($details['visits'] ?? 0);
					$uids = $details['uids'] ?? [];
					if (!is_array($uids)) $uids = [];

					$dailyStats[$date]['totalVisits'] += $visits;
					foreach ($uids as $uid => $present) {
						$dailyStats[$date]['uniqueVisitors'][$uid] = true;
					}

					$sourcesStats[$sourceName] = ($sourcesStats[$sourceName] ?? 0) + $visits;
				}
			}

			ksort($dailyStats);

			return [
				'dailyStats' => $dailyStats,
				'sourcesStats' => $sourcesStats,
			];
		}

		private function aggregateSourceDetailsFromDaySourceStats(array $daySourceStats): array {
			$sourceDetails = [];

			foreach ($daySourceStats as $sourcesByDate) {
				if (!is_array($sourcesByDate)) continue;
				foreach ($sourcesByDate as $sourceName => $details) {
					$visits = (int)($details['visits'] ?? 0);
					$uids = $details['uids'] ?? [];
					if (!is_array($uids)) $uids = [];

					if (!isset($sourceDetails[$sourceName])) {
						$sourceDetails[$sourceName] = [
							'visits' => 0,
							'uids' => [],
						];
					}

					$sourceDetails[$sourceName]['visits'] += $visits;
					foreach ($uids as $uid => $present) {
						$sourceDetails[$sourceName]['uids'][$uid] = true;
					}
				}
			}

			return $sourceDetails;
		}

		private function aggregatePageSourcesFromDays(array $pageDays): array {
			$pageSources = [];

			foreach ($pageDays as $sourcesByDate) {
				if (!is_array($sourcesByDate)) continue;
				foreach ($sourcesByDate as $sourceName => $details) {
					$visits = (int)($details['visits'] ?? 0);
					$uids = $details['uids'] ?? [];
					if (!is_array($uids)) $uids = [];

					if (!isset($pageSources[$sourceName])) {
						$pageSources[$sourceName] = [
							'visits' => 0,
							'uids' => [],
						];
					}

					$pageSources[$sourceName]['visits'] += $visits;
					foreach ($uids as $uid => $present) {
						$pageSources[$sourceName]['uids'][$uid] = true;
					}
				}
			}

			return $pageSources;
		}

		private function buildAdminClientDataset($aggregates, $window, DateTime $startDate, DateTime $endDate) {
		global $conf;

		$pagesicon = plugin_load('helper', 'pagesicon');
		$startPage = (string)($conf['start'] ?? 'start');
		$sourceDetails = $this->aggregateSourceDetailsFromDaySourceStats($aggregates['daySourceStats'] ?? []);
		$sourceOrder = array_values(array_keys($sourceDetails));
		$sources = [];
		foreach ($sourceDetails as $sourceName => $details) {
			$sources[] = [
				'name' => (string)$sourceName,
				'visits' => (int)($details['visits'] ?? 0),
				'uids' => array_values(array_keys($details['uids'] ?? [])),
			];
		}

		$pages = [];
		foreach (($aggregates['pageCounts'] ?? []) as $pageId => $details) {
			$iconHtml = $this->renderPageIconHtml($pagesicon, (string)$pageId);
			$pageSources = [];
			foreach ($this->aggregatePageSourcesFromDays($details['days'] ?? []) as $sourceName => $sourceDetails) {
				$pageSources[(string)$sourceName] = [
					'visits' => (int)($sourceDetails['visits'] ?? 0),
					'uids' => array_values(array_keys($sourceDetails['uids'] ?? [])),
				];
			}
			$pages[] = [
				'id' => (string)$pageId,
				'title' => $this->resolveDisplayTitle((string)$pageId, $startPage),
				'url' => wl((string)$pageId),
				'iconHtml' => $iconHtml,
				'sources' => $pageSources,
			];
		}

		$days = [];
		ksort($aggregates['daySourceStats']);
		foreach (($aggregates['daySourceStats'] ?? []) as $date => $sourcesByDate) {
			$daySources = [];
			foreach ($sourcesByDate as $sourceName => $sourceDetails) {
				$daySources[(string)$sourceName] = [
					'visits' => (int)($sourceDetails['visits'] ?? 0),
					'uids' => array_values(array_keys($sourceDetails['uids'] ?? [])),
				];
			}
			$days[] = [
				'date' => (string)$date,
				'sources' => $daySources,
			];
		}

		$pageDays = [];
		foreach (($aggregates['pageCounts'] ?? []) as $pageId => $details) {
			$pageDayEntries = [];
			foreach (($details['days'] ?? []) as $date => $sourcesByDate) {
				$daySources = [];
				foreach ($sourcesByDate as $sourceName => $sourceDetails) {
					$daySources[(string)$sourceName] = [
						'visits' => (int)($sourceDetails['visits'] ?? 0),
						'uids' => array_values(array_keys($sourceDetails['uids'] ?? [])),
					];
				}
				$pageDayEntries[] = [
					'date' => (string)$date,
					'sources' => $daySources,
				];
			}
			$pageDays[(string)$pageId] = $pageDayEntries;
		}

			return [
				'window' => (string)$window,
				'availableStart' => $startDate->format('Y-m-d'),
				'availableEnd' => $endDate->format('Y-m-d'),
			'sourceOrder' => $sourceOrder,
			'sources' => $sources,
			'pages' => $pages,
			'days' => $days,
			'pageDays' => $pageDays,
		];
	}

		private function renderAdminInteractiveScript($dataset, $order, $limit, $chartIdSuffix = '', $scopeId = 'visitorstats-admin', $persistUrl = true, $syncCallbackName = 'visitorstatsAdminSync') {
			$tbodyId = $scopeId . '_pages';
			$chartCanvasId = 'dailyStatsChart' . ($chartIdSuffix !== '' ? '_' . preg_replace('/[^a-z0-9_]+/i', '_', $chartIdSuffix) : '');
			$windowSetterName = 'visitorstatsSetWindow_' . preg_replace('/[^a-z0-9_]+/i', '_', (string)$scopeId);
			ob_start();
			?>
		<script>
		(() => {
				if (typeof Chart === 'undefined') return;
				const dataset = <?= json_encode($dataset) ?>;
				const order = <?= json_encode($order) ?>;
				const limit = <?= (int)$limit ?>;
				const scopeRoot = document.getElementById(<?= json_encode($scopeId) ?>) || document;
				const summaryRoot = scopeRoot.querySelector('.visitorstats-admin-summary');
				const pagesBody = document.getElementById(<?= json_encode($tbodyId) ?>);
				const trendCanvas = document.getElementById(<?= json_encode($chartCanvasId) ?>);
				if (!summaryRoot || !pagesBody || !trendCanvas) return;

				let visibleSources = {};
				(dataset.sourceOrder || []).forEach((name) => {
					visibleSources[name] = true;
				});
				let currentWindow = dataset.window || '30d';

				const uniqueCount = (arrays) => {
					const set = new Set();
				(arrays || []).forEach((items) => {
					(items || []).forEach((uid) => set.add(uid));
				});
				return set.size;
			};
			const escapeHtml = (value) => String(value)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
			const parseDate = (dateStr) => new Date(dateStr + 'T00:00:00');
			const formatDate = (dateStr) => {
				const date = parseDate(dateStr);
				return date.toLocaleDateString('fr-FR');
			};
			const periodLabels = {
				'1d': 'Sur 24h',
				'7d': 'Sur 1 semaine',
				'30d': 'Sur 1 mois',
				'90d': 'Sur 3 mois',
				'6m': 'Sur 6 mois',
				'1y': 'Sur 1 an',
				'thisyear': 'Depuis le debut de l\'annee',
				'all': 'Sur toute la periode'
			};
			const resolveRange = (windowName, endDateStr) => {
				const endDate = parseDate(endDateStr);
				const startDate = new Date(endDate);
				switch (windowName) {
					case '1d':
					case '7d':
					case '30d':
					case '90d': {
						const days = Number(windowName.replace('d', ''));
						startDate.setDate(startDate.getDate() - Math.max(0, days - 1));
						break;
					}
					case '6m':
						startDate.setMonth(startDate.getMonth() - 6);
						break;
					case '1y':
						startDate.setFullYear(startDate.getFullYear() - 1);
						break;
					case 'thisyear':
						startDate.setMonth(0, 1);
						break;
					case 'all':
						startDate.setFullYear(2000, 0, 1);
						break;
				}
				const toIso = (date) => {
					const year = date.getFullYear();
					const month = String(date.getMonth() + 1).padStart(2, '0');
					const day = String(date.getDate()).padStart(2, '0');
					return year + '-' + month + '-' + day;
				};
				return {
					start: toIso(startDate),
					end: toIso(endDate)
				};
			};
				const isRangeWithinLoadedData = (windowName) => {
					const target = resolveRange(windowName, dataset.availableEnd);
					return target.start >= dataset.availableStart && target.end <= dataset.availableEnd;
				};
				const clampRangeToLoadedData = (range) => ({
					start: range.start < dataset.availableStart ? dataset.availableStart : range.start,
					end: range.end > dataset.availableEnd ? dataset.availableEnd : range.end
				});
				let currentRange = clampRangeToLoadedData(resolveRange(currentWindow, dataset.availableEnd));
				let currentStart = currentRange.start;
				let currentEnd = currentRange.end;
				const getFilteredDays = () => {
					return (dataset.days || []).filter((day) => day.date >= currentStart && day.date <= currentEnd);
				};
			const getFilteredPages = () => {
				return (dataset.pages || []).map((page) => {
					const days = (dataset.pageDays && dataset.pageDays[page.id]) || [];
					return {
						...page,
						filteredDays: days.filter((day) => day.date >= currentStart && day.date <= currentEnd)
					};
				});
			};
			const updateRangeText = () => {
				const el = summaryRoot.querySelector('[data-vs-range-text]');
				if (!el) return;
				const label = periodLabels[currentWindow] || 'Statistiques';
				el.innerHTML = '<strong>' + escapeHtml(label) + '</strong> du ' + escapeHtml(formatDate(currentStart)) + ' au ' + escapeHtml(formatDate(currentEnd));
			};
				const updatePeriodButtons = () => {
						scopeRoot.querySelectorAll('[data-vs-window][data-vs-scope="<?= hsc($scopeId) ?>"]').forEach((link) => {
							const isActive = link.getAttribute('data-vs-window') === currentWindow;
							link.classList.toggle('is-active', isActive);
						});
				};

			const computeSummary = () => {
				let totalVisits = 0;
				const sourceUidArrays = [];
				const sourceTotals = {};
				getFilteredDays().forEach((day) => {
					Object.entries(day.sources || {}).forEach(([sourceName, stats]) => {
						if (!visibleSources[sourceName]) return;
						totalVisits += Number((stats && stats.visits) || 0);
						sourceUidArrays.push((stats && stats.uids) || []);
						sourceTotals[sourceName] = (sourceTotals[sourceName] || 0) + Number((stats && stats.visits) || 0);
					});
				});

				let pageCount = 0;
				getFilteredPages().forEach((page) => {
					let visits = 0;
					(page.filteredDays || []).forEach((day) => {
						Object.entries(day.sources || {}).forEach(([sourceName, stats]) => {
							if (!visibleSources[sourceName]) return;
							visits += Number((stats && stats.visits) || 0);
						});
					});
					if (visits > 0) pageCount += 1;
				});

				return {
					totalVisits,
					uniqueVisitors: uniqueCount(sourceUidArrays),
					pageCount,
					sourceCount: Object.keys(sourceTotals).length
				};
			};

			const renderSummary = () => {
				const summary = computeSummary();
				Object.entries(summary).forEach(([key, value]) => {
					const el = summaryRoot.querySelector('[data-vs-kpi="' + key + '"]');
					if (el) el.textContent = String(value);
				});
			};

			const computePageRows = () => {
				const rows = [];
				getFilteredPages().forEach((page) => {
					let visits = 0;
					const uidArrays = [];
					(page.filteredDays || []).forEach((day) => {
						Object.entries(day.sources || {}).forEach(([sourceName, stats]) => {
							if (!visibleSources[sourceName]) return;
							visits += Number((stats && stats.visits) || 0);
							uidArrays.push((stats && stats.uids) || []);
						});
					});
					if (visits < 1) return;
					rows.push({
						...page,
						total: visits,
						unique: uniqueCount(uidArrays)
					});
				});

				rows.sort((a, b) => {
					if (order === 'unique') {
						const uniqueCmp = b.unique - a.unique;
						if (uniqueCmp !== 0) return uniqueCmp;
					}
					const visitCmp = b.total - a.total;
					if (visitCmp !== 0) return visitCmp;
					return b.unique - a.unique;
				});

				return rows.slice(0, limit);
			};

			const renderPages = () => {
				const rows = computePageRows();
				pagesBody.innerHTML = rows.map((row) => (
					'<tr>' +
						'<td><a href="' + escapeHtml(row.url) + '" target="_blank" class="visitorstats-page-link">' +
							(row.iconHtml || '') +
							'<span><strong>' + escapeHtml(row.title) + '</strong><br><small>' + escapeHtml(row.id) + '</small></span>' +
						'</a></td>' +
						'<td>' + row.total + '</td>' +
						'<td>' + row.unique + '</td>' +
					'</tr>'
				)).join('');
			};

			const trendCtx = trendCanvas.getContext('2d');
			const trendChart = new Chart(trendCtx, {
				type: 'line',
				data: {
					labels: [],
					datasets: [
						{
							label: 'Visites totales',
							data: [],
							borderColor: 'blue',
							backgroundColor: 'rgba(0, 0, 255, 0.1)',
							fill: true,
							tension: 0.3
						},
						{
							label: 'Visiteurs uniques',
							data: [],
							borderColor: 'green',
							backgroundColor: 'rgba(0, 255, 0, 0.1)',
							fill: true,
							tension: 0.3
						}
					]
				},
				options: {
					responsive: true,
					plugins: {
						title: {
							display: true,
							text: 'Évolution des visites par jour'
						}
					},
					scales: {
						y: {
							beginAtZero: true
						}
					}
				}
			});

			const renderTrend = () => {
				const labels = [];
				const visits = [];
				const uniques = [];

				getFilteredDays().forEach((day) => {
					let totalVisits = 0;
					const uidArrays = [];
					Object.entries(day.sources || {}).forEach(([sourceName, stats]) => {
						if (!visibleSources[sourceName]) return;
						totalVisits += Number((stats && stats.visits) || 0);
						uidArrays.push((stats && stats.uids) || []);
					});

					labels.push(day.date);
					visits.push(totalVisits);
					uniques.push(uniqueCount(uidArrays));
				});

				trendChart.data.labels = labels;
				trendChart.data.datasets[0].data = visits;
				trendChart.data.datasets[1].data = uniques;
				trendChart.update();
			};
			const renderSourcesForRange = () => {
				const totals = {};
				(dataset.sourceOrder || []).forEach((name) => {
					totals[name] = 0;
				});
				getFilteredDays().forEach((day) => {
					Object.entries(day.sources || {}).forEach(([sourceName, stats]) => {
						totals[sourceName] = (totals[sourceName] || 0) + Number((stats && stats.visits) || 0);
					});
				});
					if (typeof window[<?= json_encode($syncCallbackName) ?> + 'UpdateSources'] === 'function') {
						window[<?= json_encode($syncCallbackName) ?> + 'UpdateSources'](totals);
					}
				};
			const renderAll = () => {
				updateRangeText();
				updatePeriodButtons();
				renderSummary();
				renderPages();
				renderTrend();
				renderSourcesForRange();
			};

				window[<?= json_encode($syncCallbackName) ?>] = (nextVisibleSources) => {
					visibleSources = { ...visibleSources, ...(nextVisibleSources || {}) };
					renderAll();
				};

				document.addEventListener('visitorstats:sources-visibility', (event) => {
					if (!event || !event.detail || event.detail.scopeId !== <?= json_encode($scopeId) ?>) return;
					window[<?= json_encode($syncCallbackName) ?>]((event && event.detail.visibility) || {});
				});

				window[<?= json_encode($windowSetterName) ?>] = (requestedWindow, nextHref = '') => {
					console.log('[visitorstats] setWindow', {
						scopeId: <?= json_encode($scopeId) ?>,
						requestedWindow,
						nextHref
					});
					if (!requestedWindow) return false;
					const range = clampRangeToLoadedData(resolveRange(requestedWindow, dataset.availableEnd));
					currentWindow = requestedWindow;
					currentStart = range.start;
					currentEnd = range.end;
					if (<?= $persistUrl ? 'true' : 'false' ?> && window.history && typeof window.history.replaceState === 'function' && nextHref && nextHref !== '#') {
						window.history.replaceState(null, '', nextHref);
					}
					renderAll();
					return false;
				};

				if (window.visitorstatsAdminSourceStates && window.visitorstatsAdminSourceStates[<?= json_encode($scopeId) ?>]) {
					window[<?= json_encode($syncCallbackName) ?>](window.visitorstatsAdminSourceStates[<?= json_encode($scopeId) ?>]);
				}

				scopeRoot.addEventListener('click', (event) => {
					const target = event.target && event.target.closest('[data-vs-window][data-vs-scope="<?= hsc($scopeId) ?>"]');
					if (!target) return;
					console.log('[visitorstats] delegated click', {
						scopeId: <?= json_encode($scopeId) ?>,
						requestedWindow: target.getAttribute('data-vs-window') || '',
						nextHref: target.getAttribute('data-vs-href') || ''
					});
					event.preventDefault();
					window[<?= json_encode($windowSetterName) ?>](
						target.getAttribute('data-vs-window') || '',
						target.getAttribute('data-vs-href') || ''
					);
				});

				scopeRoot.querySelectorAll('[data-vs-window][data-vs-scope="<?= hsc($scopeId) ?>"]').forEach((link) => {
					link.addEventListener('click', (event) => {
						const requestedWindow = link.getAttribute('data-vs-window') || '';
						console.log('[visitorstats] direct click', {
							scopeId: <?= json_encode($scopeId) ?>,
							requestedWindow,
							nextHref: link.getAttribute('data-vs-href') || ''
						});
						event.preventDefault();
						const nextHref = link.getAttribute('data-vs-href') || '';
						window[<?= json_encode($windowSetterName) ?>](requestedWindow, nextHref);
				});
			});

			renderAll();
		})();
		</script>
		<?php
		return ob_get_clean();
	}

	private function computeMostVisitedPages($logs, $dateStats) {
		$pageCounts = [];
    	$limitDate = new DateTime($dateStats); // Convertir dateStats
		$oneMonthAgo = (clone $limitDate)->sub(new DateInterval("P1M"));
		$oneWeekAgo = (clone $limitDate)->sub(new DateInterval("P1W"));
		$oneDayAgo = (clone $limitDate)->sub(new DateInterval("P1D"));
		$sixMonthsAgo = (clone $limitDate)->sub(new DateInterval("P6M")); // Date minimale (6 mois avant)

		$uniqArray = [];

		foreach ($logs as $log) {
	        $visitDate = new DateTime($log['timestamp']); // Assumes timestamp is a string in "Y-m-d H:i:s" format
			if ($visitDate < $sixMonthsAgo) {
				continue;
			}
			if ($visitDate > $limitDate) { // Si on dépasse la date limite
				break;
			};

			$pageId = $log['ressource']; // ou 'id' selon ton format exact
			$uid = $log['uid']; // ou 'id' selon ton format exact

			if (!isset($pageCounts[$pageId])) {
				$pageCounts[$pageId] = [
					'total' => 0,
					'totalUniq' => 0,
					'month' => 0,
					'monthUniq' => 0,
					'week' => 0,
					'weekUniq' => 0,
					'day' => 0,
					'dayUniq' => 0,
				];
			}

			$uniqKey = $uid . '-' . $pageId;
			$isFirst = isset($uniqArray[$uniqKey]);
			$uniqArray[$uniqKey] = true;

			$pageCounts[$pageId]['total']++;
			if($isFirst) $pageCounts[$pageId]['totalUniq']++;

			// Vérification si la visite est dans le dernier mois
			if ($visitDate >= $oneMonthAgo) {
				$pageCounts[$pageId]['month']++;
				if($isFirst) $pageCounts[$pageId]['monthUniq']++;
			}

			// Vérification si la visite est dans la dernière semaine
			if ($visitDate >= $oneWeekAgo) {
				$pageCounts[$pageId]['week']++;
				if($isFirst) $pageCounts[$pageId]['weekUniq']++;
			}

			// Vérification si la visite est dans les dernières 24 heures
			if ($visitDate >= $oneDayAgo) {
				$pageCounts[$pageId]['day']++;
				if($isFirst) $pageCounts[$pageId]['dayUniq']++;
			}
		}

		// Tri décroissant par nombre de visites
		arsort($pageCounts);

		return $pageCounts;
	}

	private function finalizePageCounts($pageCounts) {
		foreach ($pageCounts as &$counts) {
			$counts['totalUniq'] = isset($counts['totalUniq']) && is_array($counts['totalUniq']) ? count($counts['totalUniq']) : 0;
			$counts['monthUniq'] = isset($counts['monthUniq']) && is_array($counts['monthUniq']) ? count($counts['monthUniq']) : 0;
			$counts['weekUniq'] = isset($counts['weekUniq']) && is_array($counts['weekUniq']) ? count($counts['weekUniq']) : 0;
			$counts['dayUniq'] = isset($counts['dayUniq']) && is_array($counts['dayUniq']) ? count($counts['dayUniq']) : 0;
		}
		unset($counts);

		uasort($pageCounts, static function ($a, $b) {
			return $b['total'] <=> $a['total'];
		});

		return $pageCounts;
	}
	
	private function renderTopVisitedPagesTable($pageCounts, $limit = null) {
		if(!$limit) {
			$limit = 15;
		}

		$order = 'total';
		if(!empty($_GET['orderby'])) {
			if($_GET['orderby'] === 'week') {
				$order = 'week';
				uasort($pageCounts, function($a, $b) {
					return $b['week'] <=> $a['week'];
				});
			}
			elseif($_GET['orderby'] === 'month') {
				$order = 'month';
				uasort($pageCounts, function($a, $b) {
					return $b['month'] <=> $a['month'];
				});
			}
			elseif($_GET['orderby'] === 'day') {
				$order = 'month';
				uasort($pageCounts, function($a, $b) {
					return $b['day'] <=> $a['day'];
				});
			}
		}

		$topPages = array_slice($pageCounts, 0, $limit, true);

		$html = '
		<style>
		.top-pages-table {
			width: 100%;
			max-width: 600px;
			margin: 30px auto;
			border-collapse: collapse;
			background: #fff;
			border: 1px solid #dee2e6;
			border-radius: 8px;
			overflow: hidden;
			box-shadow: 0 4px 8px rgba(0,0,0,0.05);
		}
		.top-pages-table caption {
			font-size: 1.3em;
			padding: 10px;
			font-weight: bold;
			background: #f8f9fa;
			color: #333;
		}
		.top-pages-table th, .top-pages-table td {
			padding: 12px 16px;
			text-align: left;
			border-bottom: 1px solid #eee;
		}
		.top-pages-table th {
			background-color: #f1f3f5;
			color: #333;
			font-weight: 600;
		}
		.top-pages-table tr:last-child td {
			border-bottom: none;
		}
		</style>

		<table class="top-pages-table">
			<caption>Top ' . $limit . ' pages les plus visitées</caption>
			<tr>
				<th>Page</th>
				<th><a href="?">' . ($order == 'total'? '↓&nbsp;' : '') . '6&nbsp;mois</a></th>
				<th><a href="?orderby=month">' . ($order == 'month'? '↓&nbsp;' : '') . '1&nbsp;mois</a></th>
				<th><a href="?orderby=week">' . ($order == 'week'? '↓&nbsp;' : '') . '1&nbsp;semaine</a></th>
				<th><a href="?orderby=day">' . ($order == 'day'? '↓&nbsp;' : '') . '1&nbsp;jour</a></th>
			</tr>';

		foreach ($topPages as $pageId => $count) {
			$html .= '<tr>
				<td><a href="' . wl($pageId) . '" target="_blank">' . p_get_first_heading($pageId) . '</a><br /><small style="color:#000;">('. htmlspecialchars($pageId) . ')<small></td>
				<td>' . $count['total'] . ' (' . $count['totalUniq'] . '&nbsp;diff.)</td>
				<td>' . $count['month'] . ' (' . $count['monthUniq'] . '&nbsp;diff.)</td>
				<td>' . $count['week'] . ' (' . $count['weekUniq'] . '&nbsp;diff.)</td>
				<td>' . $count['day'] . ' (' . $count['dayUniq'] . '&nbsp;diff.)</td>
			</tr>';
		}

		$html .= '</table>';

		return $html;
}
	
	/*
	private function saveDailyStatsToFile($date, $visits, $uniqueVisitors) {
		$filePath = DOKU_INC . 'data/stats_history.json';

		// Vérifier si le fichier existe
		if (file_exists($filePath)) {
			// Lire les données existantes
			$history = json_decode(file_get_contents($filePath), true);
		} else {
			// Si le fichier n'existe pas, initialiser un tableau vide
			$history = [];
		}

		// Créer une entrée pour aujourd'hui
		$history[$date] = [
			'visits' => $visits,
			'uniqueVisitors' => [
				'today' => count($uniqueVisitors['today']),
				'week' => count($uniqueVisitors['week']),
				'month' => count($uniqueVisitors['month']),
			]
		];

		// Enregistrer le fichier avec les nouvelles données
		file_put_contents($filePath, json_encode($history, JSON_PRETTY_PRINT));
	}
*/
	private function makeHtmlList($elements) {
		
		$html = "<ul style='margin:0;padding-left:1em'>";
		foreach ($elements as $element) {
			$html .= "<li>" . hsc($element) . "</li>";
		}
		$html .= "</ul>";		
		return $html;	
	}
	

	private function readLogs($months = 6) {
		$logTable = [];
    	$currentYear = date('Y');
    	$currentMonth = date('m');

		for ($i = 0; $i < $months; $i++) { // Parcours des mois
			$month = $currentMonth - $i;
			$year = $currentYear;

			// Si le mois devient inférieur à 1, ajuster l'année et le mois
			if ($month < 1) {
				$month += 12;
				$year -= 1;
			}

			$logPath = DOKU_INC . "data/visitors_{$year}_" . str_pad($month, 2, '0', STR_PAD_LEFT) . ".log";

			$this->files[] = $logPath;
		
			if (!file_exists($logPath)) continue;
		
			$handle = @fopen($logPath, 'r');
			if ($handle === false) continue;

			while (($line = fgets($handle)) !== false) {
				$line = trim($line);
				if ($line === '') continue;

				if (!preg_match('/^([^\s]+)\s+(uid_[^\s]+)\s+([^\s]+)\s+src:\s*([^\s]*)\s+grps:\s*(.*?)\s+attributs:\s*(.*)$/', $line, $m)) {
					error_log("Ligne non reconnue : $line");
				}
				else {
					$attributes = trim($m[6]);
					$groupsRaw = trim((string)$m[5]);
					// Cherche un éventuel isAdmin dans les attributs
					$isAdmin = false;
					if (preg_match('/\bisAdmin=1\b/', $attributes, $match)) {
						$isAdmin = true;
					}

					$logTable[] = [
						'timestamp'  => $m[1],
						'uid'        => $m[2],
						'ressource'  => $m[3],
						'source'     => $m[4],
						'groups'     => ($groupsRaw === '') ? [] : preg_split('/\s+/', $groupsRaw),
						'attributes' => $attributes,
						'isAdmin'    => $isAdmin
					];
				}
			}

			fclose($handle);
		}
		
		usort($logTable, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);
		
		return $logTable;
	}

	private function computeAggregates($months, $dateStats, array $includeNamespaces = []) {
		$ignoreAdmins = $this->getConf('ignore_admins');
		$ignoreIncomingLinks = array_filter(array_map('trim', explode(';', (string)$this->getConf('ignore_incoming_links'))));
		$ignoreNamespacesRegex = $this->getConf('ignore_namespaces');
		$incomingLinks = $this->getIncomingLinks($this->getConf('incoming_links'));
		$limitDate = new DateTime($dateStats);
		$oneMonthAgo = (clone $limitDate)->sub(new DateInterval("P1M"));
		$oneWeekAgo = (clone $limitDate)->sub(new DateInterval("P1W"));
		$oneDayAgo = (clone $limitDate)->sub(new DateInterval("P1D"));
		$sixMonthsAgo = (clone $limitDate)->sub(new DateInterval("P6M"));
		$dailyStats = [];
		$sourcesStats = [];
		$pageCounts = [];
		$hasLogs = false;

		$this->iterateLogs($months, function ($log) use (
			$ignoreAdmins,
			$ignoreIncomingLinks,
			$ignoreNamespacesRegex,
			$incomingLinks,
			$limitDate,
			$oneMonthAgo,
			$oneWeekAgo,
			$oneDayAgo,
			$sixMonthsAgo,
			$includeNamespaces,
			&$dailyStats,
			&$sourcesStats,
			&$pageCounts,
			&$hasLogs
		) {
			$log = $this->normalizeAndFilterLog($log, $ignoreAdmins, $ignoreIncomingLinks, $ignoreNamespacesRegex, $incomingLinks, $includeNamespaces);
			if ($log === null) return;

			$hasLogs = true;

			$date = substr($log['timestamp'], 0, 10);
			$uid = $log['uid'];
			if (!isset($dailyStats[$date])) {
				$dailyStats[$date] = [
					'totalVisits' => 0,
					'uniqueVisitors' => []
				];
			}
			$dailyStats[$date]['totalVisits']++;
			$dailyStats[$date]['uniqueVisitors'][$uid] = true;

			$sourceName = $log['sourceName'] ?? '?';
			if (!isset($sourcesStats[$sourceName])) {
				$sourcesStats[$sourceName] = 0;
			}
			$sourcesStats[$sourceName]++;

			$visitDate = new DateTime($log['timestamp']);
			if ($visitDate < $sixMonthsAgo || $visitDate > $limitDate) {
				return;
			}

			$pageId = $log['ressource'];
			if (!isset($pageCounts[$pageId])) {
				$pageCounts[$pageId] = [
					'total' => 0,
					'totalUniq' => [],
					'month' => 0,
					'monthUniq' => [],
					'week' => 0,
					'weekUniq' => [],
					'day' => 0,
					'dayUniq' => [],
				];
			}

			$pageCounts[$pageId]['total']++;
			$pageCounts[$pageId]['totalUniq'][$uid] = true;

			if ($visitDate >= $oneMonthAgo) {
				$pageCounts[$pageId]['month']++;
				$pageCounts[$pageId]['monthUniq'][$uid] = true;
			}

			if ($visitDate >= $oneWeekAgo) {
				$pageCounts[$pageId]['week']++;
				$pageCounts[$pageId]['weekUniq'][$uid] = true;
			}

			if ($visitDate >= $oneDayAgo) {
				$pageCounts[$pageId]['day']++;
				$pageCounts[$pageId]['dayUniq'][$uid] = true;
			}
		});

		return [
			'hasLogs' => $hasLogs,
			'dailyStats' => $dailyStats,
			'sourcesStats' => $sourcesStats,
			'pageCounts' => $pageCounts,
		];
	}

	private function computeAggregatesForRange($months, DateTime $startDate, DateTime $endDate, array $includeNamespaces = []) {
		$ignoreAdmins = $this->getConf('ignore_admins');
		$ignoreIncomingLinks = array_filter(array_map('trim', explode(';', (string)$this->getConf('ignore_incoming_links'))));
		$ignoreNamespacesRegex = $this->getConf('ignore_namespaces');
		$incomingLinks = $this->getIncomingLinks($this->getConf('incoming_links'));
		$startStamp = (clone $startDate)->setTime(0, 0, 0)->getTimestamp();
		$endStamp = (clone $endDate)->setTime(23, 59, 59)->getTimestamp();

		$daySourceStats = [];
		$pageCounts = [];
		$hasLogs = false;

		$this->iterateLogs($months, function ($log) use (
			$ignoreAdmins,
			$ignoreIncomingLinks,
			$ignoreNamespacesRegex,
			$incomingLinks,
			$includeNamespaces,
			$startStamp,
			$endStamp,
			&$daySourceStats,
			&$pageCounts,
			&$hasLogs
		) {
			$log = $this->normalizeAndFilterLog($log, $ignoreAdmins, $ignoreIncomingLinks, $ignoreNamespacesRegex, $incomingLinks, $includeNamespaces);
			if ($log === null) return;
			if (($log['timestamp_unix'] ?? null) === null) return;
			if ($log['timestamp_unix'] < $startStamp || $log['timestamp_unix'] > $endStamp) return;

			$hasLogs = true;

			$date = (string)$log['date'];
			$uid = $log['uid'];
			$sourceName = $log['sourceName'] ?? '?';

			if (!isset($daySourceStats[$date])) {
				$daySourceStats[$date] = [];
			}
			if (!isset($daySourceStats[$date][$sourceName])) {
				$daySourceStats[$date][$sourceName] = [
					'visits' => 0,
					'uids' => [],
				];
			}
			$daySourceStats[$date][$sourceName]['visits']++;
			$daySourceStats[$date][$sourceName]['uids'][$uid] = true;

			$pageId = $log['ressource'];
			if (!isset($pageCounts[$pageId])) {
				$pageCounts[$pageId] = [
					'days' => [],
				];
			}
			if (!isset($pageCounts[$pageId]['days'][$date])) {
				$pageCounts[$pageId]['days'][$date] = [];
			}
			if (!isset($pageCounts[$pageId]['days'][$date][$sourceName])) {
				$pageCounts[$pageId]['days'][$date][$sourceName] = [
					'visits' => 0,
					'uids' => [],
				];
			}
			$pageCounts[$pageId]['days'][$date][$sourceName]['visits']++;
			$pageCounts[$pageId]['days'][$date][$sourceName]['uids'][$uid] = true;
		});

		return [
			'hasLogs' => $hasLogs,
			'daySourceStats' => $daySourceStats,
			'pageCounts' => $pageCounts,
		];
	}

	private function iterateLogs($months, callable $callback) {
		$currentYear = date('Y');
		$currentMonth = date('m');

		for ($i = 0; $i < $months; $i++) {
			$month = $currentMonth - $i;
			$year = $currentYear;

			if ($month < 1) {
				$month += 12;
				$year -= 1;
			}

			$logPath = DOKU_INC . "data/visitors_{$year}_" . str_pad($month, 2, '0', STR_PAD_LEFT) . ".log";
			$this->files[] = $logPath;
			if (!file_exists($logPath)) continue;

			$handle = @fopen($logPath, 'r');
			if ($handle === false) continue;

			while (($line = fgets($handle)) !== false) {
				$line = trim($line);
				if ($line === '') continue;

				$log = $this->parseLogLine($line);
				if ($log === null) continue;
				$callback($log);
			}

			fclose($handle);
		}
	}

	private function parseLogLine($line) {
		if (!preg_match('/^([^\s]+)\s+(uid_[^\s]+)\s+([^\s]+)\s+src:\s*([^\s]*)\s+grps:\s*(.*?)\s+attributs:\s*(.*)$/', $line, $m)) {
			error_log("Ligne non reconnue : $line");
			return null;
		}

		$attributes = trim($m[6]);
		$groupsRaw = trim((string)$m[5]);

		return [
			'timestamp'  => $m[1],
			'uid'        => $m[2],
			'ressource'  => $m[3],
			'source'     => $m[4],
			'groups'     => ($groupsRaw === '') ? [] : preg_split('/\s+/', $groupsRaw),
			'attributes' => $attributes,
			'isAdmin'    => (bool)preg_match('/\bisAdmin=1\b/', $attributes),
		];
	}

	private function normalizeAndFilterLog($log, $ignoreAdmins, $ignoreIncomingLinks, $ignoreNamespacesRegex, $incomingLinks, array $includeNamespaces = []) {
		if ($ignoreAdmins && !empty($log['isAdmin'])) {
			return null;
		}

		$timestamp = $this->parseLogTimestamp((string)($log['timestamp'] ?? ''));
		if ($timestamp === null) {
			return null;
		}
		$log['timestamp_unix'] = $timestamp;
		$log['date'] = date('Y-m-d', $timestamp);

		if (!empty($ignoreNamespacesRegex) && preg_match($ignoreNamespacesRegex, $log['ressource'])) {
			return null;
		}

		if (!$this->matchesIncludedNamespaces((string)$log['ressource'], $includeNamespaces)) {
			return null;
		}

		$src = $log['source'] ?? '';
		if ($src !== '') {
			$matchedSource = $this->matchIncomingSource($src, $incomingLinks);
			if ($matchedSource !== '') {
				$log['sourceName'] = $matchedSource;
			} else {
				$log['sourceName'] = $this->normalizeSourceLabel($src);
			}
		}

		if (!empty($ignoreIncomingLinks) && !empty($log['sourceName']) && in_array($log['sourceName'], $ignoreIncomingLinks, true)) {
			return null;
		}

		return $log;
	}

	private function parseLogTimestamp(string $timestamp): ?int
	{
		$timestamp = trim($timestamp);
		if ($timestamp === '') return null;

		$parsed = strtotime($timestamp);
		if ($parsed === false) {
			return null;
		}

		return $parsed;
	}

	private function parseNamespacesFilter($raw) {
		$raw = trim((string)$raw);
		if ($raw === '') {
			return [];
		}

		$items = preg_split('/[\s,;]+/', $raw) ?: [];
		$namespaces = [];
		foreach ($items as $item) {
			$item = trim((string)$item);
			if ($item === '') continue;
			$hasWildcard = substr($item, -1) === '*';
			$base = $hasWildcard ? substr($item, 0, -1) : $item;
			$base = cleanID($base);
			if ($base === '') continue;
			$namespaces[] = $hasWildcard ? rtrim($base, ':') . ':*' : $base;
		}

		return array_values(array_unique(array_filter($namespaces)));
	}

	private function matchesIncludedNamespaces($pageId, array $includeNamespaces) {
		if (empty($includeNamespaces)) {
			return true;
		}

		$pageId = cleanID((string)$pageId);
		foreach ($includeNamespaces as $namespace) {
			$namespace = trim((string)$namespace);
			if ($namespace === '') continue;

			if (substr($namespace, -1) === '*') {
				$prefix = cleanID(rtrim(substr($namespace, 0, -1), ':'));
				if ($prefix === '') continue;
				if ($pageId === $prefix || strpos($pageId, $prefix . ':') === 0) {
					return true;
				}
				continue;
			}

			$prefix = rtrim($namespace, ':');
			if ($prefix === '') continue;
			if ($pageId === $prefix || strpos($pageId, $prefix . ':') === 0) {
				return true;
			}
		}

		return false;
	}

	private function finalizeRangePageCounts($pageCounts, $order = 'visits') {
		foreach ($pageCounts as &$counts) {
			$counts['unique'] = isset($counts['unique']) && is_array($counts['unique']) ? count($counts['unique']) : 0;
		}
		unset($counts);

		uasort($pageCounts, static function ($a, $b) use ($order) {
			if ($order === 'unique') {
				$cmp = $b['unique'] <=> $a['unique'];
				if ($cmp !== 0) return $cmp;
			}

			$cmp = $b['total'] <=> $a['total'];
			if ($cmp !== 0) return $cmp;

			return $b['unique'] <=> $a['unique'];
		});

		return $pageCounts;
	}
	
	// Fonction pour récupérer les liens entrants
	private function getIncomingLinks($input) {
		$linksArray = [];
		$input = trim((string)$input);
		if ($input === '') {
			return $linksArray;
		}

		// Accept legacy values stored with literal "\n" sequences.
		$input = str_replace(["\r\n", '\n', '\r'], ["\n", "\n", ''], $input);

		// Preferred format: one rule per line, "domain > label".
		$entries = preg_split('/\R+/', $input) ?: [];

		// Backward compatibility with the legacy "url | label || url | label" format.
		if (count($entries) === 1 && strpos($input, '||') !== false) {
			$entries = explode('||', $input);
		}

		foreach ($entries as $entry) {
			$entry = trim((string)$entry);
			if ($entry === '') continue;

			if (strpos($entry, '>') !== false) {
				$parts = explode('>', $entry, 2);
			} else {
				$parts = explode('|', $entry, 2);
			}

			if (count($parts) < 2) continue;

			$url = trim((string)$parts[0]);
			$name = trim((string)$parts[1]);
			if ($url === '' || $name === '') continue;

			if (!isset($linksArray[$name])) $linksArray[$name] = [];
			$linksArray[$name][] = $this->normalizeIncomingLinkRule($url);
		}

		return $linksArray;
	}

	private function matchIncomingSource($sourceUrl, array $incomingLinks) {
		$sourceHost = $this->extractSourceHost($sourceUrl);
		$normalizedSource = $this->normalizeSourceLabel($sourceUrl);

		foreach ($incomingLinks as $sourceName => $rules) {
			foreach ($rules as $rule) {
				if (!is_array($rule)) continue;

				if (($rule['type'] ?? '') === 'host' && $sourceHost !== '') {
					if ($sourceHost === ($rule['value'] ?? '')) {
						return (string)$sourceName;
					}
				}

				if (($rule['type'] ?? '') === 'prefix') {
					$prefix = (string)($rule['value'] ?? '');
					if ($prefix !== '' && strpos($sourceUrl, $prefix) === 0) {
						return (string)$sourceName;
					}
				}

				if (($rule['type'] ?? '') === 'literal') {
					$literal = (string)($rule['value'] ?? '');
					if ($literal !== '' && ($sourceUrl === $literal || $normalizedSource === $literal)) {
						return (string)$sourceName;
					}
				}

				if (($rule['type'] ?? '') === 'regex' && $sourceHost !== '') {
					$pattern = (string)($rule['value'] ?? '');
					if ($pattern !== '' && @preg_match($pattern, $sourceHost)) {
						return (string)$sourceName;
					}
				}
			}
		}

		return '';
	}

	private function normalizeIncomingLinkRule($raw) {
		$raw = trim((string)$raw);
		if ($raw === '') {
			return ['type' => 'literal', 'value' => ''];
		}

		if ($this->isRegexIncomingLinkRule($raw)) {
			return ['type' => 'regex', 'value' => $raw];
		}

		$host = $this->extractSourceHost($raw);
		if ($host !== '') {
			return ['type' => 'host', 'value' => $host];
		}

		if (strpos($raw, '://') !== false) {
			return ['type' => 'prefix', 'value' => $raw];
		}

		return ['type' => 'literal', 'value' => strtolower($raw)];
	}

	private function isRegexIncomingLinkRule($raw) {
		$raw = trim((string)$raw);
		if ($raw === '') return false;
		if (substr($raw, 0, 1) !== '/') return false;

		return @preg_match($raw, '') !== false;
	}

	private function extractSourceHost($url) {
		$url = trim((string)$url);
		if ($url === '') return '';

		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return '';
		}

		return strtolower($host);
	}

	private function normalizeSourceLabel($sourceUrl) {
		$host = $this->extractSourceHost($sourceUrl);
		if ($host !== '') {
			return $host;
		}

		return trim((string)$sourceUrl);
	}
}
