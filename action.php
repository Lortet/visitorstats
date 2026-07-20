<?php
/**
 * Plugin visitorstats
 * Affiche des statistiques de visite 
 * Auteur: Choimetg
 */

if (!defined('DOKU_INC')) die();

class action_plugin_visitorstats extends DokuWiki_Action_Plugin {
	
	protected $logPathFctn;
	private $cookieLifeTime;

    public function __construct() {
		$this->logPathFctn = DOKU_INC . 'data/visitors_' . date('Y_m') . '.log';
		$this->cookieLifeTime = $this->getConf('cookie_lifetime');
	}
	
	public function register(Doku_Event_Handler $controller) {
		// 1. Très tôt : on génère l’UID (même si la page ne s’affiche pas)
        $controller->register_hook('DOKUWIKI_STARTED', 'BEFORE', $this, 'ensure_uid_cookie');
		
		// 2. Ensuite : on logue la visite uniquement pour l’affichage de page
        $controller->register_hook('TPL_ACT_RENDER', 'BEFORE', $this, 'handle_pageview');
		
		//
	//	$controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handle_action');
		
		
	}
/*
	public function handle_action(Doku_Event $event, $param) {
		
		$act = $event->data['act'];
        
      
      
	}
	
*/
	 /**
     * Hook DOKUWIKI_STARTED : génère un identifiant visiteur unique via cookie
     */
    public function ensure_uid_cookie(Doku_Event $event, $param) {
		$this->purgeExpiredLogsIfNeeded();
        $this->getVisitorUID(); // force la génération au plus tôt
    }
	
	public function handle_pageview(Doku_Event $event, $param) {
		if ($event->data !== 'show') return; //verifie que l'evenement est afficher une page
		
		global $ID, $INFO;
		
		$userGroups = $INFO['userinfo']['grps'] ?? [];
		if (!is_array($userGroups)) {
			$userGroups = [];
		}
		$userName = $_SERVER['REMOTE_USER'] ?? '';
		$isAdmin = !empty($INFO['isadmin']);
		
		$ignoredUsers = explode(';', $this->getConf('users_to_ignore')); //liste des usagers à ignorer 
		//$incomingLinks = $this->getIncomingLinks($this->getConf('incoming_links')); // associe le nom de la source à son url
		$confGroups = $this->explodeAndTrim($this->getConf('special_groups')); //groupe spéciaux à identifier (pour les compter à part)
		
        // Infos de visite
        $timestamp = time();
        $datetime  = date('c', $timestamp); // Format ISO8601

		
		//TODO verifier si ca marche en utiisant la premiere fonction
        $uid = $this->getVisitorUID();

		$prevVisit = $_SERVER['HTTP_REFERER'] ?? ''; //provenance
		
		
		//if (!file_exists(wikiFN($ID))) return; //verifie que la page existe, sinon elle n'est pas comptabilisée comme visite
		
		$source = '';
		$groups = ''; 
		$attributes = '';

		//si la source est spécifiée dans la config du plugin
		/*foreach ($incomingLinks as $name => $urls) {
			foreach ($urls as $url) {
				if (strpos($prevVisit, $url) === 0) {
					$source .= "$name\t" ;	
					break;
				}
			}
		}
		
		if(!$source && !empty($_GET['ref'])) {
			$source = $_GET['ref'];
		}
		else */if(!empty($prevVisit)) {
			$source = $prevVisit;
		}
		
		//si le groupe est spécifié dans la config du plugin
		foreach ($confGroups as $confGroup) {
			foreach ($userGroups as $userGroup) {
				if ($confGroup == $userGroup) {
				$groups .= "$confGroup\t";	
				}
			}
		}
		// si l'user est spécifiée dans la config du plugin
		foreach ($ignoredUsers as $ignoredUser) {
			if ($ignoredUser == $userName) {
				$attributes .= " toIgnore ";
			}				
		}
		
		// si l'user est admin
		$attributes .= " isAdmin=$isAdmin ";
		
        // Écrire dans le fichier
        $line = "$datetime\t$uid\t$ID\t src: $source grps: $groups attributs: $attributes\n";
		file_put_contents($this->logPathFctn, $line, FILE_APPEND);
	}
	
	private function getVisitorUID() {
		$cookieName = 'visitor_uid';

		// si le cookie exoiste déjà, on recupere l'id existant
        if (isset($_COOKIE[$cookieName])) {
            return $_COOKIE[$cookieName];
        }

        // Générer un UID aléatoire
        try {
        	$uid = 'uid_' . bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
        	$uid = 'uid_' . sha1(uniqid('visitorstats', true));
        }

        // Stocker dans un cookie pour 1 an
        if (headers_sent()) {
        	return $uid;
        }

        setcookie($cookieName, $uid, time() + ( $this->cookieLifeTime * 24 * 60 * 60), '/');
        $_COOKIE[$cookieName] = $uid;

        return $uid;
    }

	private function purgeExpiredLogsIfNeeded() {
		if (!$this->getConf('auto_purge_logs')) {
			return;
		}

		$maxWindow = $this->normalizeRetentionWindow($this->getConf('max_log_window'));
		if ($maxWindow === 'all') {
			return;
		}

		$cutoffStart = $this->resolveRetentionStartDate($maxWindow);
		foreach (glob(DOKU_INC . 'data/visitors_*.log') ?: [] as $path) {
			if (!preg_match('/visitors_(\d{4})_(\d{2})\.log$/', $path, $matches)) {
				continue;
			}

			$year = (int)$matches[1];
			$month = (int)$matches[2];
			if ($month < 1 || $month > 12) {
				continue;
			}

			$monthEnd = new DateTime(sprintf('%04d-%02d-01 23:59:59', $year, $month));
			$monthEnd->modify('last day of this month');
			if ($monthEnd < $cutoffStart) {
				@unlink($path);
			}
		}
	}

	private function normalizeRetentionWindow($window) {
		$window = strtolower(trim((string)$window));
		$allowed = ['1d', '7d', '30d', '90d', '6m', '1y', 'thisyear', 'all'];
		return in_array($window, $allowed, true) ? $window : 'all';
	}

	private function resolveRetentionStartDate($window) {
		$endDate = new DateTime('today');

		switch ($window) {
			case '1d':
			case '7d':
			case '30d':
			case '90d':
				return (clone $endDate)->sub(new DateInterval('P' . max(0, ((int)rtrim($window, 'd')) - 1) . 'D'));
			case '6m':
				return (clone $endDate)->sub(new DateInterval('P6M'));
			case '1y':
				return (clone $endDate)->sub(new DateInterval('P1Y'));
			case 'thisyear':
				return new DateTime(date('Y-01-01'));
			case 'all':
			default:
				return new DateTime('2000-01-01');
		}
	}

	
	
   // Explode la chaîne en utilisant le point-virgule comme délimiteur et enleve les espaces
	private function explodeAndTrim($string) {
		$string = str_replace(["\r\n", '\n', '\r'], ["\n", "\n", ''], (string)$string);
		$array = preg_split('/[\n;]+/', $string) ?: [];
		$array = array_map('trim', $array);
		$array = array_filter($array, static function ($item) {
			return $item !== '';
		});

		return array_values($array);
	}
}
