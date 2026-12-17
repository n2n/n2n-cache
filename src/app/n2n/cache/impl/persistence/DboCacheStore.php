<?php
namespace n2n\cache\impl\persistence;

use n2n\cache\CacheStore;
use n2n\cache\CacheItem;
use n2n\spec\dbo\err\DboException;
use n2n\cache\CacheStoreOperationFailedException;
use n2n\spec\dbo\Dbo;
use n2n\cache\CharacteristicsList;
use n2n\util\ex\ExUtils;

class DboCacheStore implements CacheStore {
	private string $dataTableName = 'cached_data';
	private string $characteristicTableName = 'cached_characteristic';
	private DboCacheDataSize $dboCacheDataSize = DboCacheDataSize::TEXT;
	private bool $igbinaryEnabled = false;
	private bool $tableAutoCreated = true;
	private ?DboCacheEngine $pdoCacheEngine = null;

	function __construct(private Dbo $dbo) {
	}

	function setDataTableName(string $dataTableName): static {
		$this->dataTableName = $dataTableName;
		$this->pdoCacheEngine = null;
		return $this;
	}

	function getDataTableName(): string {
		return $this->dataTableName;
	}

	public function setCharacteristicTableName(string $characteristicTableName): static {
		$this->characteristicTableName = $characteristicTableName;
		$this->pdoCacheEngine = null;
		return $this;
	}

	public function getCharacteristicTableName(): string {
		return $this->characteristicTableName;
	}

	public function setDboCacheDataSize(DboCacheDataSize $dboCacheDataSize): DboCacheStore {
		$this->dboCacheDataSize = $dboCacheDataSize;
		$this->pdoCacheEngine = null;
		return $this;
	}

	public function getDboCacheDataSize(): DboCacheDataSize {
		return $this->dboCacheDataSize;
	}

	public function isTableAutoCreated(): bool {
		return $this->tableAutoCreated;
	}

	public function setTableAutoCreated(bool $tableAutoCreated): DboCacheStore {
		$this->tableAutoCreated = $tableAutoCreated;
		return $this;
	}

	public function isIgbinaryEnabled(): bool {
		return $this->igbinaryEnabled;
	}

	/**
	 * If true {@link \igbinary_serialize()} will be used.
	 *
	 * @param bool $igbinaryEnabled
	 * @return $this
	 */
	public function setIgbinaryEnabled(bool $igbinaryEnabled): static {
		$this->igbinaryEnabled = $igbinaryEnabled;
		$this->pdoCacheEngine = null;
		return $this;
	}

	private function tableCheckedCall(\Closure $closure): mixed {
		if ($this->pdoCacheEngine === null) {
			$this->pdoCacheEngine = new DboCacheEngine($this->dbo, $this->dataTableName, $this->characteristicTableName,
					$this->dboCacheDataSize, $this->igbinaryEnabled);
		}

		try {
			return $closure();
		} catch (DboException $e) {
			// if DboException occures it is assumed that the tables are missing except it is marked as deadlock
			if (!$this->tableAutoCreated || $e->isDeadlock()) {
				throw new CacheStoreOperationFailedException($e->getMessage(), previous: $e);
			}

			try {
				// where a the tables already exist (return value of checkTables() or not can not at this can not be
				// used to determine if the thrown DboExcpetion was caused by missing tables or not since an other
				// thread could have created these tables in the mean time. So there will be made another attempt
				// to execute the closure.
				$this->checkTables();
				return $closure();
			} catch (DboException $e) {
				throw new CacheStoreOperationFailedException($e->getMessage(), previous: $e);
			}
		}
	}

	/**
	 * @throws DboException
	 */
	private function checkTables(): void {
		$tablesCreated = false;

		$metaManager = $this->dbo->createMetaManager();
		$dataBase = $metaManager->createDataBase();

		if (!$this->pdoCacheEngine->doesDataTableExist($dataBase)) {
			$this->pdoCacheEngine->createDataTable($dataBase);
			$tablesCreated = true;
		}

		if (!$this->pdoCacheEngine->doesCharacteristicTableExist($dataBase)) {
			$this->pdoCacheEngine->createCharacteristicTable($dataBase);
			$tablesCreated = true;
		}

		if (!$tablesCreated) {
			return;
		}

		try {
			$metaManager->flush();
		} catch (DboException $e) {
			try {
				$dataBase = $metaManager->createDataBase();
				if ($this->pdoCacheEngine->doesDataTableExist($dataBase)
						&& $this->pdoCacheEngine->doesCharacteristicTableExist($dataBase)) {
					return;
				}
			} catch (DboException $e) {}

			throw $e;
		}
	}

	public function store(string $name, CharacteristicsList $characteristicsList, mixed $data, ?\DateInterval $ttl = null,
			?\DateTimeInterface $now = null): void {
		$now ??= new \DateTime();
		$createdAt = $now->getTimestamp();
		$expiresAt = null;
		if ($ttl !== null) {
			$expiresAt = $now->add($ttl)->getTimestamp();
		}

		$this->tableCheckedCall(/** @throws DboException */ function ()
					use (&$name, &$characteristicsList, &$data, &$createdAt, &$expiresAt) {
				$this->pdoCacheEngine->write($name, $characteristicsList, $data, $createdAt, $expiresAt);
			});
	}

	public function get(string $name, CharacteristicsList $characteristicsList, ?\DateTimeInterface $now = null): ?CacheItem {
		$expiredByTime = ($now ?? new \DateTime())->getTimestamp();

		$result = $this->tableCheckedCall(/** @throws DboException */ function () use (&$name, &$characteristicsList, &$expiredByTime) {
			return $this->pdoCacheEngine->read($name, $characteristicsList, $expiredByTime);
		});

		return self::parseCacheItem($result);
	}

	private static function parseCacheItem(?array $result): ?CacheItem {
		if ($result === null) {
			return null;
		}

		return new CacheItem($result[DboCacheEngine::NAME_COLUMN], $result[DboCacheEngine::CHARACTERISTICS_COLUMN],
				$result[DboCacheEngine::DATA_COLUMN]);
	}

	public function remove(string $name, CharacteristicsList $characteristicsList): void {
		$this->tableCheckedCall(/** @throws DboException */ function () use (&$name, &$characteristicsList) {
			$this->pdoCacheEngine->delete($name, $characteristicsList);
		});
	}

	public function findAll(string $name, ?CharacteristicsList $characteristicNeedlesList = null, ?\DateTimeInterface $now = null): array {
		$expiredByTime = ($now ?? new \DateTime())->getTimestamp();

		$results = $this->tableCheckedCall(/** @throws DboException */ function () use ($name, $characteristicNeedlesList,
				$expiredByTime) {
			return $this->pdoCacheEngine->findBy($name, $characteristicNeedlesList, $expiredByTime);
		});

		return array_map(fn ($result) => self::parseCacheItem($result), $results);
	}

	public function removeAll(?string $name, ?CharacteristicsList $characteristicNeedlesList = null): void {
		$this->tableCheckedCall(/** @throws DboException */ function () use ($name, $characteristicNeedlesList) {
			$this->pdoCacheEngine->deleteBy($name, $characteristicNeedlesList);
		});
	}

	public function clear(): void {
		$this->tableCheckedCall(/** @throws DboException */ function () {
			$this->pdoCacheEngine->clear();
		});
	}

	public function garbageCollect(?\DateInterval $maxLifetime = null, ?\DateTimeInterface $now = null): void {
		$now ??= new \DateTime();
		$this->tableCheckedCall(/** @throws DboException */ function() use (&$now) {
			$this->pdoCacheEngine->deleteExpiredByTime($now->getTimestamp());
		});

		if ($maxLifetime === null) {
			return;
		}

		$createdBy = ExUtils::try(fn () => $now->sub($maxLifetime));
		$this->tableCheckedCall(/** @throws DboException */ function() use (&$createdBy) {
			$this->pdoCacheEngine->deleteCreatedByTime($createdBy->getTimestamp());
		});
	}
}

