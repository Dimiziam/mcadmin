<?php

require_once 'Rediska.php';

/**
 * TRedis
 *
 * Class to work with redis
 *
 * @package Tools
 * @copyright (C) 2012 point.od.ua <support@point.od.ua>
 * @author Tishenko Vladimir <vagrand@mail.ru>
 */
class TRedis {

	/**
	 * Suffix of the Redis set that holds the cache keys of a tag.
	 * Tags used to be lists (LREM + RPUSH on every tagged read, O(n) per call);
	 * old lists under the bare tag name are still read and deleted.
	 */
	const TAG_SET_SUFFIX = ':keys';

	/**
	 * Variable to stopre instance of class
	 *
	 * @var TRedis
	 */
	private static $_instance = null;

	/**
	 * Variable to store Redis config
	 *
	 * @var array
	 */
	private $_config = array();

	/**
	 * Variable to store Redis connection
	 *
	 * @var array
	 */
	private $_connections = array();

	/**
	 * Variable to store aliases of connections for this call of
	 * class instance
	 *
	 * @var array
	 */
	private $_currentConnectionAliases = array();

	/**
	 * Class constructor
	 *
	 * @param array $config
	 * @return void
	 */
	public function __construct($config)
	{
		// Check config
		if (empty($config)) {
			throw new Exception('Empty config', 'empty_config');
		}

		// Store config
		$this->_config = $config;
	}

	/**
	 * Method return instance of current class.
	 * Instance has to be created by method self::create()
	 *
	 * @param string|array $alias - Redis connection alias
	 * @return TRedis
	 */
	public static function instance($alias)
	{
		// Check instance
		if (empty(self::$_instance)) {
			throw new Exception('Instance wasn\'t created yet', 'empty_instance');
		}

		// Open connection(s)
		self::$_instance->openConnections($alias);

		// Return instance
		return self::$_instance;
	}

	/**
	 * Method to open connections to Redis DB
	 *
	 * @param string|array $alias - Redis connection alias
	 * @throws Exception
	 * @return void
	 */
	public function openConnections($alias)
	{
		// Aliases
		if (empty($alias)) {
			throw new Exception('Empty connection alias(es)', 'empty_cinnection_alias');
		}

		// Prepare connection aliases
		$aliases = is_array($alias) ? $alias : array($alias);

		// Open connections
		foreach ($aliases as $alias) {
			// Check is connection already open
			if (empty($this->_connections[$alias])) {
				// Check is exists config for connection with such alias
				if (empty($this->_config[$alias])) {
					throw new Exception('Not exists config for alias "' . $alias . '"');
				}

				// Create connection
				$this->_connections[$alias] = new Rediska($this->_config[$alias]);
			}
		}

		// Store current connection aliases
		$this->_currentConnectionAliases = $aliases;
	}

	/**
	 * Method to create class entity
	 *
	 * @param array $config
	 * @return TRedis
	 */
	public static function create($config)
	{
		return self::$_instance = new TRedis($config);
	}

	/**
	 * Method to delete all keys by tag(s)
	 *
	 * @param string|array $tag - tag name
	 * @return bool
	 */
	public function deleteByTag($tag)
	{
		// Prepare tag
		$tags = is_array($tag) ? $tag : array($tag);

		// Process connections
		$result = true;
		foreach ($this->_currentConnectionAliases as $alias) {
			// Get Rediska connection
			$connection = $this->_connections[$alias];

			// Process tags
			foreach ($tags as $tag) {
				// Get tag keys
				$tagKeys = $this->_getTagKeys($connection, $tag);

				// Delete values of all keys
				if (!empty($tagKeys) && !$connection->delete($tagKeys)) {
					$result = false;
				}

				// Delete the tag set and the legacy tag list
				$connection->delete(array($tag . self::TAG_SET_SUFFIX, $tag));
			}
		}

		return $result;
	}

	/**
	 * Method to get values of all keys by tag(s)
	 *
	 * @param string|array $tag - tag name
	 * @return mixed
	 */
	public function getByTag($tag)
	{
		// Prepare tag
		$tags = is_array($tag) ? $tag : array($tag);

		// Process connections
		$results = array();
		foreach ($this->_currentConnectionAliases as $alias) {
			// Get Rediska connection
			$connection = $this->_connections[$alias];

			// Process tags
			foreach ($tags as $tag) {
				// Get tag keys
				$tagKeys = $this->_getTagKeys($connection, $tag);

				// Get keys values
				if (!empty($tagKeys)) {
					$results[$alias] = !empty($results[$alias]) ? $results[$alias] : array();
					$results[$alias][$tag] = $connection->get($tagKeys);
				}
			}
		}

		// Prepare and return result
		reset($results);
		return sizeof($results) > 1 ? $results : current($results);
	}

	/**
	 * Method to get info from cache by some key and add this key to some tag
	 * 
	 * @param string $tag
	 * @param mixed $key
	 * @return mixed
	 */
	public function getWithTag($tag, $key)
	{
		// Add keys to tag
		if (is_array($key)) { 
			foreach ($key as $currentKey) {
				$this->addKeyToTag($tag, $currentKey);
			}
		} else {
			$this->addKeyToTag($tag, $key);
		}
		
		// Get info from Redis
		return $this->get($key);
	}
	
	/**
	 * Method to add cache key to cache tag
	 *
	 * @param string|array $tag - tag name
	 * @param string|array $key
	 * @return mixed
	 */
	public function addKeyToTag($tag, $key)
	{
		// Prepare tag
		$tags = is_array($tag) ? $tag : array($tag);

		// Prepare current keys
		$keys = is_array($key) ? array_keys($key) : array($key);
		
		// Process connections
		$result = true;
		foreach ($this->_currentConnectionAliases as $alias) {
			// Get Rediska connection
			$connection = $this->_connections[$alias];

			// Process tags
			foreach ($tags as $tag) {
				// Process keys
				foreach ($keys as $key) {
					// Add key to tag set (no-op if already there)
					$connection->addToSet($tag . self::TAG_SET_SUFFIX, $key);
				}
			}
		}

		return $result;
	}
	
	/**
	 * Method to store string or array of strings into Redis by tag(s)
	 *
	 * @param string|array $tag - tag name
	 * @param string|array $key
	 * @param string $value
	 * @return mixed
	 */
	public function setByTag($tag, $key, $value = null)
	{
		// Prepare tag
		$tags = is_array($tag) ? $tag : array($tag);

		// Prepare keys
		$keys = is_array($key) ? array_keys($key) : array($key);
		
		// Process connections
		$result = true;
		foreach ($this->_currentConnectionAliases as $alias) {
			// Get Rediska connection
			$connection = $this->_connections[$alias];

			// Process tags
			foreach ($tags as $tag) {
				// Process keys
				foreach ($keys as $key) {
					// Add key to tag set (no-op if already there)
					$connection->addToSet($tag . self::TAG_SET_SUFFIX, $key);
				}
			}

			// Set info
			if (!$connection->set($key, $value)) {
				$result = false;
			}
		}

		return $result;
	}

	/**
	 * Method to get all cache keys of a tag: members of the tag set
	 * plus entries of a legacy tag list, if one is left
	 *
	 * @param Rediska $connection
	 * @param string $tag
	 * @return array
	 */
	private function _getTagKeys($connection, $tag)
	{
		$setKeys = $connection->getSet($tag . self::TAG_SET_SUFFIX);
		$listKeys = $connection->getList($tag);

		return array_values(array_unique(array_merge(
			is_array($setKeys) ? $setKeys : array(),
			is_array($listKeys) ? $listKeys : array()
		)));
	}

	/**
	 * Method to get Rediska connection
	 *
	 * @param string $alias - Redis connection alias
	 * @return Rediska
	 */
	private function _getConnection($alias)
	{
		// Check is connection already open
		if (empty($this->_connections[$alias])) {
			// Check is exists config for connection with such alias
			if (empty($this->_config[$alias])) {
				throw new Exception('Not exists config for alias "' . $alias . '"', 'no_config');
			}

			// Create connection
			$this->_connections[$alias] = new Rediska($this->_config[$alias]);
		}

		return $this->_connections[$alias];
	}

	/**
	 * Magic method to call Rediska methods
	 *
	 * @param string $name - method name
	 * @param array $arguments - method arguments
	 * @return mixed
	 */
	public function __call($name, $arguments = array()) {
		// Process methods
		$results = array();
		foreach ($this->_currentConnectionAliases as $alias) {
			// Get Rediska connection
			$connection = $this->_connections[$alias];

			// Check is method exists
			if (!method_exists($connection, $name)) {
				throw new Exception('Not exists method Rediska::' . $name . '()');
			}

			// Call method
			$results[$alias] = call_user_func_array(array($connection, $name), $arguments);
		}

		// Prepare and return result
		reset($results);
		return sizeof($results) > 1 ? $results : current($results);
	}
}