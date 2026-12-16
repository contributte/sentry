<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Nette\DI\Container;

/**
 * Container with given services, services with null value are registered but not created yet
 */
class ServiceContainer extends Container
{

	/**
	 * @param array<string, object|null> $services
	 */
	public function __construct(private array $services)
	{
		parent::__construct();
	}

	/**
	 * @return list<string>
	 */
	public function findByType(string $type): array
	{
		return array_keys(array_filter(
			$this->services,
			static fn (?object $service, string $name): bool => $service === null ? str_starts_with($name, $type . '#') : $service instanceof $type,
			ARRAY_FILTER_USE_BOTH
		));
	}

	/**
	 * @return list<string>
	 */
	public function findAutowired(string $type, bool $preferredOnly = false): array
	{
		return $this->findByType($type);
	}

	public function isCreated(string $name): bool
	{
		return ($this->services[$name] ?? null) !== null;
	}

	public function getService(string $name): object
	{
		return $this->services[$name] ?? throw new \RuntimeException(sprintf('Service %s cannot be created', $name));
	}

	public function getByType(string $type, bool $throw = true): ?object
	{
		foreach ($this->findByType($type) as $name) {
			return $this->getService($name);
		}

		return null;
	}

}
