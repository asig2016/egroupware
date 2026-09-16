<?php
/**
 * EGroupware API - Authentication
 *
 * @link http://www.egroupware.org
 * @author Ralf Becker <ralfbecker@outdoor-training.de>
 * @author Miles Lott <milos@groupwhere.org>
 * @copyright 2004 by Miles Lott <milos@groupwhere.org>
 * @license http://opensource.org/licenses/lgpl-license.php LGPL - GNU Lesser General Public License
 * @package api
 * @subpackage auth
 * @version $Id$
 */

namespace EGroupware\Api;

// allow to set an application depending authentication type (eg. for syncml, groupdav, ...)
if (!empty($GLOBALS['egw_info']['server']['auth_type_'.$GLOBALS['egw_info']['flags']['currentapp']]))
{
	$GLOBALS['egw_info']['server']['auth_type'] = $GLOBALS['egw_info']['server']['auth_type_'.$GLOBALS['egw_info']['flags']['currentapp']];
}
if(empty($GLOBALS['egw_info']['server']['auth_type']))
{
	$GLOBALS['egw_info']['server']['auth_type'] = 'sql';
}
//error_log('using auth_type='.$GLOBALS['egw_info']['server']['auth_type'].', currentapp='.$GLOBALS['egw_info']['flags']['currentapp']);

/**
 * Authentication, password hashing and crypt functions
 *
 * Many functions based on code from Frank Thomas <frank@thomas-alfeld.de>
 * which can be seen at http://www.thomas-alfeld.de/frank/
 *
 * Other functions from class.common.inc.php originally from phpGroupWare
 */
class Auth
{
	static $error;

	/**
	 * Holds instance of backend
	 *
	 * @var auth_backend
	 */
	private $backend;

	/**
	 * Specialchars as considered by crackcheck method
	 */
	const SPECIALCHARS = '~!@#$%^&*_-+=`|\(){}[]:;"\'<>,.?/';

	/**
	 * Constructor
	 *
	 * @param Backend $type =null default is type from session / auth or login, or if not set config
	 * @throws Exception\AssertionFailed if backend is not an Auth\Backend
	 */
	function __construct($type=null)
	{
		$this->backend = self::backend($type);
	}

	/**
	 * Get current backend
	 *
	 * @return string
	 */
	public static function backendType()
	{
		return Cache::getSession(__CLASS__, 'backend');
	}

	/**
	 * Instantiate a backend
	 *
	 * Type will be stored in session, to automatic use the same type eg. for conditional use of SAML.
	 *
	 * @param string $type =null default is type from session / auth or login, or if not set config
	 * @param bool $save_in_session default true, false: do not store backend
	 * @return Auth\Backend|Auth\BackendSSO
	 */
	static function backend($type=null, $save_in_session=true)
	{
		if (!isset($type))
		{
			$type = self::backendType() ?: null;
		}
		// do we have a hostname specific auth type set
		if (!isset($type) && !empty($GLOBALS['egw_info']['server']['auth_type_host']) &&
			Header\Http::host() === $GLOBALS['egw_info']['server']['auth_type_hostname'])
		{
			$type = $GLOBALS['egw_info']['server']['auth_type_host'];
		}
		if (!isset($type))
		{
			$type = $GLOBALS['egw_info']['server']['auth_type'];

			$account_repository = $GLOBALS['egw_info']['server']['account_repository'] ?? $type;
			if (!empty($GLOBALS['egw_info']['server']['auth_fallback']) && $type !== $account_repository)
			{
				$backend = new Auth\Fallback($type, $account_repository);
				self::log("Instantiated Auth\\Fallback('$type', '$account_repository')");
				$type = "fallback:$type:$account_repository";
			}
		}
		if (!isset($backend))
		{
			[$t, $p1, $p2] = explode(':', $type)+[null,null,null];
			$backend_class = __CLASS__.'\\'.ucfirst($t);

			// try old location / name, if not found
			if (!class_exists($backend_class) && class_exists('auth_'.$t))
			{
				$backend_class = 'auth_'.$t;
			}
			$backend = new $backend_class($p1, $p2);
			self::log("Instantiated $backend_class() (for type '$type')");
		}

		if (!($backend instanceof Auth\Backend))
		{
			throw new Exception\AssertionFailed("Auth backend class $backend_class is NO EGroupware\\Api\Auth\\Backend!");
		}
		if ($save_in_session)
		{
			Cache::setSession(__CLASS__, 'backend', $type);
		}

		return $backend;
	}

	/**
	 * Log $message to auth.log, if enabled
	 *
	 * @param string $message
	 * @return void
	 */
	public static function log(string $message)
	{
		if (!empty($GLOBALS['egw_info']['server']['auth_log']) &&
			($fp = fopen($GLOBALS['egw_info']['server']['files_dir'].'/auth.log', 'a')))
		{
			fwrite($fp, date('Y-m-d H:i:s: ').$message."\n");
			fclose($fp);
		}
	}

	/**
	 * Name of the session-variable used to remember the language selected on the login-screen
	 */
	const LOGIN_LANG = 'egw_login_lang';

	/**
	 * Get the language selected on the login-screen, if it is a valid one
	 *
	 * @param bool $remembered =false true: fall back to the language remembered by login(), eg. after a SSO redirect
	 * @return string|null 2-letter language-code or null, if none (valid) given
	 */
	public static function selectedLang(bool $remembered=false)
	{
		foreach([$_POST['lang'] ?? null, $_GET['lang'] ?? null,
			$remembered && self::stashValid() ? $_SESSION[self::LOGIN_LANG] ?? null : null] as $lang)
		{
			if (!empty($lang) && is_string($lang) && preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $lang))
			{
				return $lang;
			}
		}
		return null;
	}

	/**
	 * Name of the session-variable used to remember the phpgw_* parameters of the login-request
	 */
	const LOGIN_PARAMS = 'egw_login_params';

	/**
	 * Most phpgw_* parameters loginParams() takes, and the longest value
	 *
	 * login() stores them in the session of a not yet authenticated request, so without a limit anyone
	 * could have the server store as much as the request size allows.
	 */
	const LOGIN_PARAMS_MAX = 5;
	const LOGIN_PARAMS_MAX_LENGTH = 4096;

	/**
	 * Name of the session-variable with the time login() remembered language and phpgw_* parameters
	 */
	const LOGIN_STASHED = 'egw_login_stashed';

	/**
	 * Seconds the remembered language and phpgw_* parameters stay valid
	 *
	 * They are only cleared by a successful login, so one of an abandoned SSO login would otherwise
	 * still forward a much later login in the same browser session.
	 */
	const LOGIN_STASH_TTL = 900;

	/**
	 * Get the phpgw_* parameters (eg. phpgw_forward) of the login-request
	 *
	 * They are lost, if the login-form is submitted with GET (eg. by clicking a SSO discovery button), as
	 * that replaces the query-part of the form-action, and again by the redirects to the IdP and back.
	 *
	 * @param bool $remembered =false true: fall back to the parameters remembered by login(), eg. after a SSO redirect
	 * @return array name => value pairs, empty array if none given
	 */
	public static function loginParams(bool $remembered=false)
	{
		$params = [];
		foreach($_REQUEST as $name => $value)
		{
			// strict name pattern: the name is later reflected into a hidden input, so it must not be able to
			// break out of the attribute (PHP does NOT mangle ", < or > in parameter names)
			if (is_string($value) && strlen($value) <= self::LOGIN_PARAMS_MAX_LENGTH &&
				preg_match('/^phpgw_[a-z0-9_]+$/', $name))
			{
				$params[$name] = $value;
				if (count($params) >= self::LOGIN_PARAMS_MAX) break;
			}
		}
		if (!$params && $remembered && self::stashValid() && is_array($_SESSION[self::LOGIN_PARAMS] ?? null))
		{
			$params = $_SESSION[self::LOGIN_PARAMS];
		}
		return $params;
	}

	/**
	 * Is the language and phpgw_* parameters login() remembered recent enough to be used
	 */
	protected static function stashValid() : bool
	{
		return isset($_SESSION[self::LOGIN_STASHED]) && time() - (int)$_SESSION[self::LOGIN_STASHED] <= self::LOGIN_STASH_TTL;
	}

	/**
	 * Forget the language and phpgw_* parameters login() remembered
	 */
	public static function clearLoginStash() : void
	{
		unset($_SESSION[self::LOGIN_LANG], $_SESSION[self::LOGIN_PARAMS], $_SESSION[self::LOGIN_STASHED]);
	}

	/**
	 * Check a phpgw_forward target stays on this server
	 *
	 * The target comes from the request, and a SSO login forwards to it without the user doing anything.
	 * Only an absolute path ("/index.php?...") or a relative one ("index.php?...") is accepted:
	 * Session::link() puts the webserver_url and a "/" in front of a relative target, and a browser reads
	 * "/\host" as "//host" and drops tabs, newlines and leading spaces before it parses a URL. So neither
	 * a backslash nor any control character or space is allowed in the path, and nothing like a scheme.
	 * loginForward() makes a relative target absolute before linking it, see there.
	 *
	 * @param string $forward
	 * @return bool false for anything a browser could take as another host or scheme
	 */
	public static function isLocalForward(string $forward) : bool
	{
		if (preg_match('/[\x00-\x1f\x7f]/', $forward))
		{
			return false;
		}
		[$path] = explode('?', $forward, 2);

		return strpos($path, '\\') === false && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) &&
			preg_match('#^(/(?!/)|[a-z0-9_.-])#i', $path);
	}

	/**
	 * Where to go after a login: the phpgw_forward of the request, if it is local, or /index.php
	 *
	 * @return array [$url, $extra_vars] for Egw::redirect_link()
	 */
	public static function loginForward() : array
	{
		// the login form posts the forward as it stood in the request, url-encoded: decoded like the GET one, or
		// Session::link() encodes its "%5C" (a namespaced menuaction) once more and index.php refuses "%255C"
		$forward = $_GET['phpgw_forward'] ?? $_POST['phpgw_forward'] ?? null;
		$forward = is_string($forward) ? urldecode($forward) : null;
		if (!is_string($forward) || $forward === '' || !self::isLocalForward($forward))
		{
			return ['/index.php', 'cd=yes'];
		}
		// a relative target becomes absolute: Session::link() prefixes nothing, if it already contains
		// "<webserver_url>/", and enforce_ssl then glues "https://".$host directly in front of it -
		// "x@evil.example/egroupware/" came out as "https://<host>x@evil.example/egroupware/"
		if ($forward[0] !== '/')
		{
			$forward = '/'.$forward;
		}
		[$forward, $extra_vars] = explode('?', $forward, 2) + [null, ''];
		// only append cd=yes, if there is not already a cd value!
		if (strpos($extra_vars, 'cd=') === false)
		{
			$extra_vars .= ($extra_vars ? '&' : '') . 'cd=yes';
		}
		return [$forward, $extra_vars];
	}

	/**
	 * Finish a successful SSO login: apply what the login-screen selected, and tell where to go next
	 *
	 * The language and phpgw_* parameters are lost by the redirects to the IdP and back, login() remembered
	 * them. Called from login.php and from api/oauth.php, where the providers with the EGroupware OAuth
	 * proxy as redirect URL (Google, Microsoft) come back.
	 *
	 * @return array [$url, $extra_vars] for Egw::redirect_link()
	 */
	public static function finishSsoLogin() : array
	{
		if (($lang = self::selectedLang(true)) &&
			$lang != ($GLOBALS['egw_info']['user']['preferences']['common']['lang'] ?? null))
		{
			$GLOBALS['egw']->preferences->add('common', 'lang', $lang, 'session');
		}
		$_GET += self::loginParams(true);
		self::clearLoginStash();

		// check if new translations are available
		Translation::check_invalidate_cache();

		return self::loginForward();
	}

	/**
	 * Attempt a SSO login
	 *
	 * A different then the default backend can be selected by setting request parameter auth to the backend or
	 * setting "auth=$backend" to an arbitrary value eg. with a submit button named like that.
	 * To secure this behavior the server config "${auth}_discovery" has to be set (to a non-empty value)!
	 *
	 * @return string sessionid on successful login or null
	 * @throws Exception\AssertionFailed
	 */
	static function login()
	{
		if (!empty($_REQUEST['auth']))
		{
			$type = $_REQUEST['auth'];
		}
		// to not allow enabling all sort of auth plugins by simply calling login.php?auth=xyz we require the
		// plugin to be enabled via "${auth}_discovery" server config
		if (!empty($type) && empty($GLOBALS['egw_info']['server'][$type.'_discovery']))
		{
			$type = null;
		}

		// now we need a (not yet authenticated) session so SAML / auth source selected "survives" eg. the SAML redirects
		if (!Session::get_sessionid() || session_status() === PHP_SESSION_NONE)
		{
			if (session_status() === PHP_SESSION_NONE)
			{
				session_start();
			}
			Session::egw_setcookie(Session::EGW_SESSION_NAME, session_id());
		}

		$backend = self::backend($type ?? null, !empty($type));

		if (!($backend instanceof Auth\BackendSSO))
		{
			return null;
		}
		// remember language selected on the login-screen and phpgw_* parameters eg. phpgw_forward,
		// as both are lost by the redirects to the IdP and back
		if (($lang = self::selectedLang()))
		{
			$_SESSION[self::LOGIN_LANG] = $lang;
			$_SESSION[self::LOGIN_STASHED] = time();
		}
		if (($params = self::loginParams()))
		{
			$_SESSION[self::LOGIN_PARAMS] = $params;
			$_SESSION[self::LOGIN_STASHED] = time();
		}
		return $backend->login();
	}

	/**
	 * Attempt SSO logout
	 *
	 * @return null
	 * @throws Exception\AssertionFailed
	 */
	function logout()
	{
		return $this->backend instanceof Auth\BackendSSO ? $this->backend->logout() : null;
	}

	/**
	 * Return (which) parts of session needed by current auth backend
	 *
	 * If this returns any key(s), the session is NOT destroyed by Api\Session::destroy,
	 * just everything but the keys is removed.
	 *
	 * @return array of needed keys in session
	 */
	function needSession()
	{
		return method_exists($this->backend, 'needSession') ? $this->backend->needSession() : [];
	}

	/**
	 * check if users are supposed to change their password every x sdays, then check if password is of old age
	 * or the devil-admin reset the users password and forced the user to change his password on next login.
	 *
	 * @param string& $message =null on return false: message why password needs to be changed
	 * @return boolean true: all good, false: password change required, null: password expires in N days
	 */
	static function check_password_change(&$message=null)
	{
		// dont check anything for anonymous sessions/ users that are flagged as anonymous
		if (is_object($GLOBALS['egw']->session) && $GLOBALS['egw']->session->session_flags == 'A') return true;

		// some statics (and initialisation to make information and timecalculation a) more readable in conditions b) persistent per request
		static $UserKnowsAboutPwdChange=null;
		static $alpwchange_val=null;
		static $pwdTsChecked=null;
		static $passwordAgeBorder=null;
		static $daysLeftUntilChangeReq=null;
		// the statics belong to one session: check again, if the process continues with another one, eg. a different user logged in
		static $checked_session=null;
		$session_id = is_object($GLOBALS['egw']->session) ? $GLOBALS['egw']->session->sessionid : null;
		if ($checked_session !== $session_id)
		{
			$UserKnowsAboutPwdChange = $alpwchange_val = $pwdTsChecked = $passwordAgeBorder = $daysLeftUntilChangeReq = null;
			$checked_session = $session_id;
		}

		// if user has to be warned about an upcomming passwordchange, remember for the session, that he was informed
		if (is_null($UserKnowsAboutPwdChange)) $UserKnowsAboutPwdChange = Cache::getSession('phpgwapi','auth_UserKnowsAboutPwdChange');

		// retrieve the timestamp regarding the last change of the password from auth system and store it with the session
		if (is_null($pwdTsChecked) && is_null($alpwchange_val) || (string)$alpwchange_val === '0')
		{
			$alpwchange_val = Cache::getSession('phpgwapi','auth_alpwchange_val'); // set that one with the session stored value
			// initalize statics - better readability of conditions
			if (is_null($alpwchange_val) || (string)$alpwchange_val === '0')
			{
				$backend = self::backend();
				// this may change behavior, as it should detect forced PasswordChanges from your Authentication System too.
				// on the other side, if your auth system does not require an forcedPasswordChange, you will not be asked.
				if (method_exists($backend,'getLastPwdChange'))
				{
					$alpwchange_val = $backend->getLastPwdChange($GLOBALS['egw']->session->account_lid);
					$pwdTsChecked = true;
				}
				// if your authsystem does not provide that information, its likely, that you cannot change your password there,
				// thus checking for expiration, is not needed
				if ($alpwchange_val === false)
				{
					$alpwchange_val = null;
				}
				//error_log(__METHOD__.__LINE__.'#'.$alpwchange_val.'# is null:'.is_null($alpwchange_val).'# is empty:'.empty($alpwchange_val).'# is set:'.isset($alpwchange_val));
				Cache::setSession('phpgwapi', 'auth_alpwchange_val', $alpwchange_val);
			}
		}
		// if neither timestamp isset return true, nothing to do (exept this means the password is too old)
		if (is_null($alpwchange_val) &&
			empty($GLOBALS['egw_info']['server']['change_pwd_every_x_days']))
		{
			return true;
		}
		if (is_null($passwordAgeBorder) && !empty($GLOBALS['egw_info']['server']['change_pwd_every_x_days']))
		{
			$passwordAgeBorder = (DateTime::to('now','ts')-($GLOBALS['egw_info']['server']['change_pwd_every_x_days']*86400));
		}
		if (is_null($daysLeftUntilChangeReq) && !empty($GLOBALS['egw_info']['server']['warn_about_upcoming_pwd_change']))
		{
			// maxage - passwordage = days left until change is required
			$daysLeftUntilChangeReq = ((float)$GLOBALS['egw_info']['server']['change_pwd_every_x_days'] - ((DateTime::to('now','ts')-
				(float)($alpwchange_val?:0))/86400));
		}
		if ($alpwchange_val == 0 ||	// admin requested password change
			$passwordAgeBorder > $alpwchange_val ||	// change password every N days policy requests change
			// user should be warned N days in advance about change and is not yet
			!empty($GLOBALS['egw_info']['server']['change_pwd_every_x_days']) &&
			!empty($GLOBALS['egw_info']['user']['apps']['preferences']) &&
			!empty($GLOBALS['egw_info']['server']['warn_about_upcoming_pwd_change']) &&
			$GLOBALS['egw_info']['server']['warn_about_upcoming_pwd_change'] > $daysLeftUntilChangeReq &&
			$UserKnowsAboutPwdChange !== true)
		{
			if ($alpwchange_val == 0)
			{
				$message = lang('An admin required that you must change your password upon login.');
			}
			elseif ($passwordAgeBorder > $alpwchange_val && $alpwchange_val > 0)
			{
				error_log(__METHOD__.' Password of '.$GLOBALS['egw_info']['user']['account_lid'].' ('.$GLOBALS['egw_info']['user']['account_fullname'].') is of old age.'.array2string(array(
					'ts'=> $alpwchange_val,
					'date'=>DateTime::to($alpwchange_val))));
				$message = lang('It has been more then %1 days since you changed your password',$GLOBALS['egw_info']['server']['change_pwd_every_x_days']);
			}
			else
			{
				// login page does not inform user about passwords about to expire
				if ($GLOBALS['egw_info']['flags']['currentapp'] !== 'login' &&
					($GLOBALS['egw_info']['flags']['currentapp'] !== 'home' ||
						strpos($_SERVER['SCRIPT_NAME'], '/home/') !== false))
				{
					$UserKnowsAboutPwdChange = true;
					Cache::setSession('phpgwapi', 'auth_UserKnowsAboutPwdChange', $UserKnowsAboutPwdChange);
				}
				$message = lang('Your password is about to expire in %1 days, you may change your password now',round($daysLeftUntilChangeReq));
				// user has no rights to change password --> do NOT warn, as only forced check ignores rights
				if ($GLOBALS['egw']->acl->check('nopasswordchange', 1, 'preferences')) return true;
				return null;
			}
			return false;
		}
		return true;
	}

	/**
	 * fetch the last pwd change for the user
	 *
	 * @param string $username username of account to authenticate
	 * @return mixed false or shadowlastchange*24*3600
	 */
	function getLastPwdChange($username)
	{
		if (method_exists($this->backend,'getLastPwdChange'))
		{
			return $this->backend->getLastPwdChange($username);
		}
		return false;
	}

	/**
	 * changes account_lastpwd_change in ldap datababse
	 *
	 * @param int $account_id account id of user whose passwd should be changed
	 * @param string $passwd must be cleartext, usually not used, but may be used to authenticate as user to do the change -> ldap
	 * @param int $lastpwdchange must be a unixtimestamp
	 * @return boolean true if account_lastpwd_change successful changed, false otherwise
	 */
	function setLastPwdChange($account_id=0, $passwd=NULL, $lastpwdchange=NULL)
	{
		if (method_exists($this->backend,'setLastPwdChange'))
		{
			return $this->backend->setLastPwdChange($account_id, $passwd, $lastpwdchange);
		}
		return false;
	}

	/**
	 * How long to cache authentication, before asking backend again
	 */
	const AUTH_CACHE_TIME = 3600;

	/**
	 * Password authentication against authentication backend
	 *
	 * @param string $username username of account to authenticate
	 * @param string $passwd corresponding password
	 * @param string $passwd_type ='text' 'text' for cleartext passwords (default)
	 * @return boolean true if successful authenticated, false otherwise
	 */
	function authenticate($username, $passwd, $passwd_type='text')
	{
		if (preg_match(Auth\Token::TOKEN_REGEXP, $passwd, $matches))
		{
			$log_passwd = substr($passwd, 0, strlen(Auth\Token::PREFIX)+1+strlen($matches[1]));
			$log_passwd .= str_repeat('*', strlen($passwd)-strlen($log_passwd));
		}
		else
		{
			$log_passwd = str_repeat('*', strlen($passwd));
		}
		$ret = Cache::getCache($GLOBALS['egw_info']['server']['install_id'],
			__CLASS__, sha1($username.':'.$passwd.':'.$passwd_type.':'.get_class($this->backend)), function($username, $passwd, $passwd_type) use ($log_passwd)
		{
			$ret = $this->backend->authenticate($username, $passwd, $passwd_type);
			self::log(get_class($this->backend)."('$username', '$log_passwd', '$passwd_type') returned ".json_encode($ret));
			return $ret;
		}, [$username, $passwd, $passwd_type], self::AUTH_CACHE_TIME);
		self::log(__METHOD__."('$username', '$log_passwd', '$passwd_type') returned ".json_encode($ret));
		return $ret;
	}

	/**
	 * Calls crackcheck to enforce password strength (if configured) and changes password
	 *
	 * @param string $old_passwd must be cleartext
	 * @param string $new_passwd must be cleartext
	 * @param int $account_id account id of user whose passwd should be changed
	 * @throws Exception\WrongUserinput if configured password strength is not meat
	 * @throws Exception from backends having extra requirements
	 * @return boolean true if password successful changed, false otherwise
	 */
	function change_password($old_passwd, $new_passwd, $account_id=0)
	{
		if (($err = self::crackcheck($new_passwd,null,null,null,$account_id)))
		{
			self::log(__METHOD__."(..., $account_id) new password rejected by crackcheck: $err");
			throw new Exception\WrongUserinput($err);
		}
		if (($ret = $this->backend->change_password($old_passwd, $new_passwd, $account_id)))
		{
			// If the caller does not know the real old password (eg. an admin resetting someone
			// else's), try to recover it from one of their existing sessions, BEFORE destroy_all()
			// below ends it, so we can still invalidate the right Auth::authenticate() cache entry.
			// This recovered value is used ONLY for that cache key just below - it must NEVER be
			// passed to changepwd() (unchanged, still uses the original $old_passwd argument), as
			// Mail\Hooks::changepassword() deliberately skips syncing stored mail credentials when
			// old_passwd is empty: an admin resetting a users login password must not thereby also
			// gain that users mail credentials.
			$cache_old_passwd = $old_passwd !== '' ? $old_passwd : Session::get_password_from_session($account_id);

			if ($account_id == $GLOBALS['egw']->session->account_id)
			{
				// need to change current users password in session
				$GLOBALS['egw']->session->passwd = $new_passwd;
				$GLOBALS['egw_info']['user']['account_lastpwd_change'] = DateTime::to('now','ts');
				// invalidate EGroupware session, as password is stored in egw_info in session
				Egw::invalidate_session_cache();
			}
			// end other sessions of this account, so a stolen one can not keep using the old password
			$GLOBALS['egw']->session->destroy_all($account_id, true);

			Accounts::cache_invalidate($account_id);

			self::changepwd($old_passwd, $new_passwd, $account_id);

			// unset (possibly) cached authentication
			if ($cache_old_passwd !== null && $cache_old_passwd !== '')
			{
				Cache::unsetCache($GLOBALS['egw_info']['server']['install_id'],
								  __CLASS__, sha1(Accounts::id2name($account_id) . ':' . $cache_old_passwd . ':text:' . get_class($this->backend))
				);
			}
			Cache::unsetCache($GLOBALS['egw_info']['server']['install_id'],
							  __CLASS__, sha1(Accounts::id2name($account_id) . ':' . $new_passwd . ':text:' . get_class($this->backend))
			);
		}
		self::log(__METHOD__."(..., $account_id) returned ".json_encode($ret));
		return $ret;
	}

	/**
	 * Call all changepwd hooks to re-encrypt mail credentials and let apps know about the change
	 *
	 * This method does not verification of the given passwords!
	 * ´
	 * @param string $old_passwd old password
	 * @param string $new_passwd =null new password, default session password
	 * @param int $account_id =null account_id, default current user
	 */
	static function changepwd($old_passwd, $new_passwd=null, $account_id=null)
	{
		if (!isset($account_id)) $account_id = $GLOBALS['egw']->session->account_id;
		if (!isset($new_passwd)) $new_passwd = $GLOBALS['egw']->session->passwd;

		// run changepwasswd hook
		$GLOBALS['hook_values'] = array(
			'account_id'  => $account_id,
			'account_lid' => Accounts::id2name($account_id),
			'old_passwd'  => $old_passwd,
			'new_passwd'  => $new_passwd,
		);
		Hooks::process($GLOBALS['hook_values']+array(
			'location' => 'changepassword'
		),False,True);	// called for every app now, not only enabled ones)
	}

	/**
	 * return a random string of size $size either just alphanumeric or with special chars
	 *
	 * @param int $size size of random string to return
	 * @param bool $use_specialchars =false false: only letters and numbers, true: incl. special chars
	 * @return string
	 * @throws \Exception if it was not possible to gather sufficient entropy.
	 */
	static function randomstring($size, $use_specialchars=false)
	{
		$random_char = array(
			'0','1','2','3','4','5','6','7','8','9','a','b','c','d','e','f',
			'g','h','i','j','k','l','m','n','o','p','q','r','s','t','u','v',
			'w','x','y','z','A','B','C','D','E','F','G','H','I','J','K','L',
			'M','N','O','P','Q','R','S','T','U','V','W','X','Y','Z'
		);

		// we need special chars
		if ($use_specialchars)
		{
			$random_char = array_merge($random_char, str_split(str_replace('\\', '', self::SPECIALCHARS)), $random_char);
		}

		$s = '';
		for ($i=0; $i < $size; $i++)
		{
			$s .= $random_char[random_int(0, count($random_char)-1)];
		}
		return $s;
	}

	/**
	 * encrypt password
	 *
	 * uses the encryption type set in setup and calls the appropriate encryption functions
	 *
	 * @param $password password to encrypt
	 */
	static function encrypt_password($password,$sql=False)
	{
		if($sql)
		{
			return self::encrypt_sql($password);
		}
		return self::encrypt_ldap($password);
	}

	/**
	 * compares an encrypted password
	 *
	 * encryption type set in setup and calls the appropriate encryption functions
	 *
	 * @param string $cleartext cleartext password
	 * @param string $encrypted encrypted password, can have a {hash} prefix, which overrides $type
	 * @param string $type_in type of encryption
	 * @param string $username used as optional key of encryption for md5_hmac
	 * @param string &$type =null on return detected type of hash
	 * @return boolean
	 */
	static function compare_password($cleartext, $encrypted, $type_in, $username='', &$type=null)
	{
		// allow to specify the hash type to prefix the hash, to easy migrate passwords from ldap
		$type = $type_in;
		$saved_enc = $encrypted;
		$matches = null;
		if (preg_match('/^\\{([a-z_5]+)\\}(.+)$/i',$encrypted,$matches))
		{
			$type = strtolower($matches[1]);
			$encrypted = $matches[2];

			switch($type)	// some hashs are specially "packed" in ldap
			{
				case 'md5':
					$encrypted = implode('',unpack('H*',base64_decode($encrypted)));
					break;
				case 'plain':
				case 'crypt':
					// nothing to do
					break;
				default:
					$encrypted = $saved_enc;
					break;
			}
		}
		elseif($encrypted[0] == '$')
		{
			$type = 'crypt';
		}

		switch($type)
		{
			case 'plain':
				$ret = $cleartext === $encrypted;
				break;
			case 'smd5':
				$ret = self::smd5_compare($cleartext,$encrypted);
				break;
			case 'sha':
				$ret = self::sha_compare($cleartext,$encrypted);
				break;
			case 'ssha':
				$ret = self::ssha_compare($cleartext,$encrypted);
				break;
			case 'crypt':
			case 'des':
			case 'md5_crypt':
			case 'blowish_crypt':	// was for some time a typo in setup
			case 'blowfish_crypt':
			case 'ext_crypt':
			case 'sha256_crypt':
			case 'sha512_crypt':
				$ret = self::crypt_compare($cleartext, $encrypted, $type);
				break;
			case 'md5_hmac':
				$ret = self::md5_hmac_compare($cleartext,$encrypted,$username);
				break;
			default:
				$type = 'md5';
				// fall through
			case 'md5':
				$ret = md5($cleartext) === $encrypted;
				break;
		}
		//error_log(__METHOD__."('$cleartext', '$encrypted', '$type_in', '$username') type='$type' returning ".array2string($ret));
		return $ret;
	}

	/**
	 * Parameters used for crypt: const name, salt prefix, len of random salt, postfix
	 *
	 * @var array
	 */
	static $crypt_params = array(	//
		'crypt' => array('CRYPT_STD_DES', '', 2, ''),
		'ext_crypt' => array('CRYPT_EXT_DES', '_J9..', 4, ''),
		'md5_crypt' => array('CRYPT_MD5', '$1$', 8, '$'),
		//'old_blowfish_crypt' => array('CRYPT_BLOWFISH', '$2$', 13, ''),	// old blowfish hash not in line with php.net docu, but could be in use
		'blowfish_crypt' => array('CRYPT_BLOWFISH', '$2a$12$', 22, ''),	// $2a$12$ = 2^12 = 4096 rounds
		// password_hash($pwd, PASSWORD_BCRYPT) uses $2y$10$
		'password_bcrypt' => array('CRYPT_BLOWFISH', '$2y$10$', 22, ''),	// $2y$10$ = 2^10 = 1024 rounds
		'sha256_crypt' => array('CRYPT_SHA256', '$5$', 16, '$'),	// no "round=N$" --> default of 5000 rounds
		'sha512_crypt' => array('CRYPT_SHA512', '$6$', 16, '$'),	// no "round=N$" --> default of 5000 rounds
	);

	/**
	 * compare crypted passwords for authentication whether des,ext_des,md5, or blowfish crypt
	 *
	 * @param string $form_val user input value for comparison
	 * @param string $db_val   stored value / hash (from database)
	 * @param string &$type    detected crypt type on return
	 * @return boolean	 True on successful comparison
	*/
	static function crypt_compare($form_val, $db_val, &$type)
	{
		// detect type of hash by salt part of $db_val
		list($first, $dollar, $salt, $salt2) = explode('$', $db_val);
		foreach(self::$crypt_params as $type => $params)
		{
			list(,$prefix, $random, $postfix) = $params;
			list(,$d) = explode('$', $prefix)+[null,null];
			if ($dollar === $d || !$dollar && ($first[0] === $prefix[0] || $first[0] !== '_' && !$prefix))
			{
				$len = !$postfix ? strlen($prefix)+$random : strlen($prefix.$salt.$postfix);
				// sha(256|512) might contain options, explicit $rounds=N$ prefix in salt
				if (($type == 'sha256_crypt' || $type == 'sha512_crypt') && substr($salt, 0, 7) === 'rounds=')
				{
					$len += strlen($salt2)+1;
				}
				break;
			}
		}

		$full_salt = substr($db_val, 0, $len);
		$new_hash = crypt($form_val, $full_salt);
		//error_log(__METHOD__."('$form_val', '$db_val') type=$type --> len=$len --> salt='$full_salt' --> new_hash='$new_hash' returning ".array2string($db_val === $new_hash));

		return $db_val === $new_hash;
	}

	/**
	 * encrypt password for ldap
	 *
	 * uses the encryption type set in setup and calls the appropriate encryption functions
	 *
	 * @param string $password password to encrypt
	 * @param string $type =null default to $GLOBALS['egw_info']['server']['ldap_encryption_type']
	 * @return string
	 */
	static function encrypt_ldap($password, $type=null)
	{
		if (is_null($type)) $type = $GLOBALS['egw_info']['server']['ldap_encryption_type'];

		$salt = '';
		switch(strtolower($type))
		{
			default:	// eg. setup >> config never saved
			case 'des':
			case 'blowish_crypt':	// was for some time a typo in setup
				$type = $type == 'blowish_crypt' ? 'blowfish_crypt' : 'crypt';
				// fall through
			case 'crypt':
			case 'sha256_crypt':
			case 'sha512_crypt':
			case 'blowfish_crypt':
			case 'md5_crypt':
			case 'ext_crypt':
				list($const, $prefix, $len, $postfix) = self::$crypt_params[$type];
				if(defined($const) && constant($const) == 1)
				{
					$salt = $prefix.self::randomstring($len).$postfix;
					$e_password = '{crypt}'.crypt($password, $salt);
					break;
				}
				self::$error = 'no '.str_replace('_', ' ', $type);
				$e_password = false;
				break;
			case 'md5':
				/* New method taken from the openldap-software list as recommended by
				 * Kervin L. Pierre" <kervin@blueprint-tech.com>
				 */
				$e_password = '{md5}' . base64_encode(pack("H*",md5($password)));
				break;
			case 'smd5':
				$salt = self::randomstring(16);
				$hash = md5($password . $salt, true);
				$e_password = '{SMD5}' . base64_encode($hash . $salt);
				break;
			case 'sha':
				$e_password = '{SHA}' . base64_encode(sha1($password,true));
				break;
			case 'ssha':
				$salt = self::randomstring(16);
				$hash = sha1($password . $salt, true);
				$e_password = '{SSHA}' . base64_encode($hash . $salt);
				break;
			case 'plain':
				// if plain no type is prepended
				$e_password = $password;
				break;
		}
		//error_log(__METHOD__."('$password', ".array2string($type).") returning ".array2string($e_password).(self::$error ? ' error='.self::$error : ''));
		return $e_password;
	}

	/**
	 * Create a password for storage in the accounts table
	 *
	 * @param string $password
	 * @param string $type =null default $GLOBALS['egw_info']['server']['sql_encryption_type'], if valid otherwise blowfish_crypt
	 * @return string hash
	 */
	static function encrypt_sql($password, $type=null)
	{
		/* Grab configured type, or default to md5() (old method) */
		if (is_null($type))
		{
			$type = @$GLOBALS['egw_info']['server']['sql_encryption_type'] ?
				strtolower($GLOBALS['egw_info']['server']['sql_encryption_type']) : 'md5';
		}
		switch($type)
		{
			case 'plain':
				// since md5 is the default, type plain must be prepended, for eGroupware to understand
				$e_password = '{PLAIN}'.$password;
				break;

			case 'md5':
				/* This is the old standard for password storage in SQL */
				$e_password = md5($password);
				break;


			default:
				$type = 'blowfish_crypt';
				// fall throught
			// all other types are identical to ldap, so no need to doublicate the code here
			case 'des':
			case 'crypt':
			case 'sha256_crypt':
			case 'sha512_crypt':
			case 'blowfish_crypt':
			case 'md5_crypt':
			case 'ext_crypt':
			case 'smd5':
			case 'sha':
			case 'ssha':
				$e_password = self::encrypt_ldap($password, $type);
				break;
		}
		//error_log(__METHOD__."('$password') using '$type' returning ".array2string($e_password).(self::$error ? ' error='.self::$error : ''));
		return $e_password;
	}

	/**
	 * Get available password hashes sorted by securest first
	 *
	 * @param string &$securest =null on return securest available hash
	 * @return array hash => label
	 */
	public static function passwdhashes(&$securest=null)
	{
		$hashes = array();

		/* Check for available crypt methods based on what is defined by php */
		if(defined('CRYPT_BLOWFISH') && CRYPT_BLOWFISH == 1)
		{
			$hashes['blowfish_crypt'] = 'blowfish_crypt';
		}
		if(defined('CRYPT_SHA512') && CRYPT_SHA512 == 1)
		{
			$hashes['sha512_crypt'] = 'sha512_crypt';
		}
		if(defined('CRYPT_SHA256') && CRYPT_SHA256 == 1)
		{
			$hashes['sha256_crypt'] = 'sha256_crypt';
		}
		if(defined('CRYPT_MD5') && CRYPT_MD5 == 1)
		{
			$hashes['md5_crypt'] = 'md5_crypt';
		}
		if(defined('CRYPT_EXT_DES') && CRYPT_EXT_DES == 1)
		{
			$hashes['ext_crypt'] = 'ext_crypt';
		}
		$hashes += array(
			'ssha' => 'ssha',
			'smd5' => 'smd5',
			'sha'  => 'sha',
		);
		if(@defined('CRYPT_STD_DES') && CRYPT_STD_DES == 1)
		{
			$hashes['crypt'] = 'crypt';
		}

		$hashes += array(
			'md5' => 'md5',
			'plain' => 'plain',
		);

		// mark the securest algorithm for the user
		$securest = key($hashes);
		$hashes[$securest] .= ' ('.lang('securest').')';

		return $hashes;
	}

	/**
	 * Checks if a given password is "safe"
	 *
	 * @link http://technet.microsoft.com/en-us/library/cc786468(v=ws.10).aspx
	 * In contrary to whats documented in above link, windows seems to treet numbers as delimiters too.
	 *
	 * Windows compatible check is $reqstrength=3, $minlength=7, $forbid_name=true
	 *
	 * @param string $passwd
	 * @param int $reqstrength =null defaults to whatever set in config for "force_pwd_strength"
	 * @param int $minlength =null defaults to whatever set in config for "check_save_passwd"
	 * @param string $forbid_name =null if "yes" username or full-name split by delimiters AND longer then 3 chars are
	 *  forbidden to be included in password, default to whatever set in config for "passwd_forbid_name"
	 * @param array|int $account =null array with account_lid and account_fullname or account_id for $forbid_name check
	 * @return mixed false if password is considered "safe" (or no requirements) or a string $message if "unsafe"
	 */
	static function crackcheck($passwd, $reqstrength=null, $minlength=null, $forbid_name=null, $account=null)
	{
		if (!isset($reqstrength)) $reqstrength = $GLOBALS['egw_info']['server']['force_pwd_strength'];
		if (!isset($minlength)) $minlength = $GLOBALS['egw_info']['server']['force_pwd_length'];
		if (!isset($forbid_name)) $forbid_name = $GLOBALS['egw_info']['server']['passwd_forbid_name'];

		// load preferences translations, as changepassword get's called from admin too
		Translation::add_app('preferences');

		// check for and if necessary convert old values True and 5 to new separate values for length and char-classes
		if ($GLOBALS['egw_info']['server']['check_save_passwd'] || $reqstrength == 5)
		{
			if (!isset($reqstrength) || $reqstrength == 5)
			{
				Config::save_value('force_pwd_strength', $reqstrength=4, 'phpgwapi');
			}
			if (!isset($minlength))
			{
				Config::save_value('force_pwd_length', $minlength=7, 'phpgwapi');
			}
			Config::save_value('check_save_passwd', null, 'phpgwapi');
		}

		$errors = array();

		if ($minlength && strlen($passwd) < $minlength)
		{
			$errors[] = lang('password must have at least %1 characters', $minlength);
		}

		if ($forbid_name === 'yes')
		{
			if (!$account || !is_array($account) && !($account = $GLOBALS['egw']->accounts->read($account)))
			{
				throw new Exception\WrongParameter('crackcheck(..., forbid_name=true, account) requires account-data!');
			}
			$parts = preg_split("/[,._ \t0-9-]+/", $account['account_fullname'].','.$account['account_lid']);
			foreach($parts as $part)
			{
				if (strlen($part) > 2 && stripos($passwd, $part) !== false)
				{
					$errors[] = lang('password contains with "%1" a parts of your user- or full-name (3 or more characters long)', $part);
					break;
				}
			}
		}

		if ($reqstrength)
		{
			$missing = array();
			if (!preg_match('/(.*\d.*){'. ($non=1). ',}/',$passwd))
			{
				$missing[] = lang('numbers');
			}
			if (!preg_match('/(.*[[:upper:]].*){'. ($nou=1). ',}/',$passwd))
			{
				$missing[] = lang('uppercase letters');
			}
			if (!preg_match('/(.*[[:lower:]].*){'. ($nol=1). ',}/',$passwd))
			{
				$missing[] = lang('lowercase letters');
			}
			if (!preg_match('/['.preg_quote(self::SPECIALCHARS, '/').']/', $passwd))
			{
				$missing[] = lang('special characters');
			}
			if (4 - count($missing) < $reqstrength)
			{
				$errors[] = lang('password contains only %1 of required %2 character classes: no %3',
					4-count($missing), $reqstrength, implode(', ', $missing));
			}
		}
		if ($errors)
		{
			return lang('Your password does not have required strength:').
				"<br/>\n- ".implode("<br/>\n- ", $errors);
		}
		return false;
	}

	/**
	 * compare SMD5-encrypted passwords for authentication
	 *
	 * @param string $form_val user input value for comparison
	 * @param string $db_val stored value (from database)
	 * @return boolean True on successful comparison
	*/
	static function smd5_compare($form_val,$db_val)
	{
		/* Start with the first char after {SMD5} */
		$hash = base64_decode(substr($db_val,6));

		/* SMD5 hashes are 16 bytes long */
		$orig_hash = cut_bytes($hash, 0, 16);	// binary string need to use cut_bytes, not mb_substr(,,'utf-8')!
		$salt = cut_bytes($hash, 16);

		$new_hash = md5($form_val . $salt,true);
		//echo '<br>  DB: ' . base64_encode($orig_hash) . '<br>FORM: ' . base64_encode($new_hash);

		return strcmp($orig_hash,$new_hash) == 0;
	}

	/**
	 * compare SHA-encrypted passwords for authentication
	 *
	 * @param string $form_val user input value for comparison
	 * @param string $db_val   stored value (from database)
	 * @return boolean True on successful comparison
	*/
	static function sha_compare($form_val,$db_val)
	{
		/* Start with the first char after {SHA} */
		$hash = base64_decode(substr($db_val,5));
		$new_hash = sha1($form_val,true);
		//echo '<br>  DB: ' . base64_encode($orig_hash) . '<br>FORM: ' . base64_encode($new_hash);

		return strcmp($hash,$new_hash) == 0;
	}

	/**
	 * compare SSHA-encrypted passwords for authentication
	 *
	 * @param string $form_val user input value for comparison
	 * @param string $db_val   stored value (from database)
	 * @return boolean	 True on successful comparison
	*/
	static function ssha_compare($form_val,$db_val)
	{
		/* Start with the first char after {SSHA} */
		$hash = base64_decode(substr($db_val, 6));

		// SHA-1 hashes are 160 bits long
		$orig_hash = cut_bytes($hash, 0, 20);	// binary string need to use cut_bytes, not mb_substr(,,'utf-8')!
		$salt = cut_bytes($hash, 20);
		$new_hash = sha1($form_val . $salt,true);

		//error_log(__METHOD__."('$form_val', '$db_val') hash='$hash', orig_hash='$orig_hash', salt='$salt', new_hash='$new_hash' returning ".array2string(strcmp($orig_hash,$new_hash) == 0));
		return strcmp($orig_hash,$new_hash) == 0;
	}

	/**
	 * compare md5_hmac-encrypted passwords for authentication (see RFC2104)
	 *
	 * @param string $form_val user input value for comparison
	 * @param string $db_val   stored value (from database)
	 * @param string $_key       key for md5_hmac-encryption (username for imported smf users)
	 * @return boolean	 True on successful comparison
	 */
	static function md5_hmac_compare($form_val,$db_val,$_key)
	{
		$key = str_pad(strlen($_key) <= 64 ? $_key : pack('H*', md5($_key)), 64, chr(0x00));
		$md5_hmac = md5(($key ^ str_repeat(chr(0x5c), 64)) . pack('H*', md5(($key ^ str_repeat(chr(0x36), 64)). $form_val)));

		return strcmp($md5_hmac,$db_val) == 0;
	}
}