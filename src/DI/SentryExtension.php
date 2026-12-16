<?php declare(strict_types = 1);

namespace Contributte\Sentry\DI;

use Contributte\Sentry\Integration\ExtraIntegration;
use Contributte\Sentry\Integration\NetteApplicationIntegration;
use Contributte\Sentry\Integration\NetteRequestFetcher;
use Contributte\Sentry\Integration\NetteSecurityIntegration;
use Contributte\Sentry\Integration\NetteSessionIntegration;
use Contributte\Sentry\Sentry;
use Contributte\Sentry\Tracy\MultiLogger;
use Contributte\Sentry\Tracy\SentryLogger;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\PhpGenerator\ClassType;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Psr\Log\LoggerInterface;
use Sentry\ClientInterface;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\Integration\FrameContextifierIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\ModulesIntegration;
use Sentry\Integration\RequestIntegration;
use Sentry\Integration\TransactionIntegration;
use Sentry\Serializer\RepresentationSerializerInterface;
use Sentry\Transport\TransportInterface;
use stdClass;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * @method stdClass getConfig()
 */
class SentryExtension extends CompilerExtension
{

	public function getConfigSchema(): Schema
	{
		return Expect::structure([
			'enable' => Expect::bool()->before(fn ($s): mixed => is_scalar($s) ? filter_var($s, FILTER_VALIDATE_BOOLEAN) : $s)->default(false),
			'client' => Expect::array()->default([]),
			'clientBuilder' => Expect::array()->default([]),
			'integrations' => Expect::bool()->default(true),
			'logger' => Expect::structure([
				'captureMessages' => Expect::bool()->default(true),
				// Defaults are defined in SentryLogger, list defaults would be merged with user config
				'captureLevels' => Expect::listOf('string')->nullable()->default(null),
			]),
		]);
	}

	public function loadConfiguration(): void
	{
		$config = $this->getConfig();

		if (!$config->enable) {
			return;
		}

		$builder = $this->getContainerBuilder();

		$builder->addDefinition($this->prefix('multiLogger'))
			->setFactory(MultiLogger::class);

		$sentryLogger = $builder->addDefinition($this->prefix('sentryLogger'))
			->setFactory(SentryLogger::class)
			->addSetup('setCaptureMessages', [$config->logger->captureMessages])
			->setAutowired(false);

		$builder->addDefinition($this->prefix('client'))
			->setType(ClientInterface::class)
			->setFactory([Sentry::class, 'register'], [
		[
				'client' => $this->buildClientOptions(),
				'clientBuilder' => $this->buildClientBuilderOptions(),
			]])
			// NetteRequestFetcher uses Nette HTTP request of the container of the active client
			->addSetup([NetteRequestFetcher::class, 'bindContainer'], ['@self', '@container'])
			->setAutowired(false);

		if ($config->logger->captureLevels !== null) {
			$sentryLogger->addSetup('setCaptureLevels', [$config->logger->captureLevels]);
		}
	}

	public function beforeCompile(): void
	{
		if (!$this->getConfig()->enable) {
			return;
		}

		$builder = $this->getContainerBuilder();
		$tracyLogger = $this->findTracyLogger();

		// MultiLogger replaces Tracy logger (Sentry logger + Tracy logger)
		$builder->getDefinition($tracyLogger)->setAutowired(false);

		$multiLogger = $builder->getDefinition($this->prefix('multiLogger'));
		assert($multiLogger instanceof ServiceDefinition);
		$multiLogger
			->addSetup('addLogger', [$this->prefix('@sentryLogger')])
			->addSetup('addLogger', ['@' . $tracyLogger]);
	}

	public function afterCompile(ClassType $class): void
	{
		if (!$this->getConfig()->enable) {
			return;
		}

		$initialize = $class->getMethod('initialize');
		$initialize->addBody('$this->getService(?);', [$this->prefix('client')]);
		$initialize->addBody(Debugger::class . '::setLogger($this->getService(?));', [$this->prefix('multiLogger')]);
	}

	/**
	 * Finds Tracy logger service (registered by Tracy extension, usually as tracy.logger)
	 */
	private function findTracyLogger(): string
	{
		$builder = $this->getContainerBuilder();

		if ($builder->hasDefinition('tracy.logger')) {
			return 'tracy.logger';
		}

		$loggers = array_diff(
			array_keys($builder->findByType(ILogger::class)),
			[$this->prefix('multiLogger'), $this->prefix('sentryLogger')]
		);

		if (count($loggers) !== 1) {
			throw new InvalidConfigurationException(sprintf(
				"Extension '%s' requires exactly one Tracy logger service (%s), %s found. Register Tracy extension (Tracy\\Bridges\\Nette\\TracyExtension) as 'tracy'.",
				$this->name,
				ILogger::class,
				$loggers === [] ? 'none' : implode(', ', $loggers)
			));
		}

		return array_values($loggers)[0];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildClientOptions(): array
	{
		$config = $this->getConfig();
		$client = $config->client;
		$integrations = $client['integrations'] ?? [];

		// Callable, which filters SDK default integrations, e.g. Closure::fromCallable([@filter, integrations])
		if ($integrations instanceof Statement || $integrations instanceof Reference) {
			if ($config->integrations) {
				throw new InvalidConfigurationException(sprintf(
					"The item '%s › client › integrations' can be a callable only if default integrations are disabled ('%s › integrations: false').",
					$this->name,
					$this->name
				));
			}

			return $client;
		}

		if (!is_array($integrations)) {
			throw new InvalidConfigurationException(sprintf("The item '%s › client › integrations' expects to be array or callable.", $this->name));
		}

		foreach ($integrations as $key => $integration) {
			$integrations[$key] = $this->toStatement($integration, sprintf('client › integrations › %s', $key), IntegrationInterface::class);
		}

		if ($config->integrations) {
			$integrations = [...$integrations, ...$this->getDefaultIntegrations()];
		}

		if ($integrations !== [] || array_key_exists('integrations', $client)) {
			$client['integrations'] = $integrations;
		}

		return $client;
	}

	/**
	 * Integrations of this extension, user integrations of the same class take precedence (the SDK keeps the first one)
	 *
	 * @return Statement[]
	 */
	private function getDefaultIntegrations(): array
	{
		return [
			// Sentry
			new Statement(EnvironmentIntegration::class),
			new Statement(ErrorListenerIntegration::class),
			new Statement(ExceptionListenerIntegration::class),
			new Statement(FatalErrorListenerIntegration::class),
			new Statement(FrameContextifierIntegration::class, [null]),
			new Statement(ModulesIntegration::class),
			new Statement(RequestIntegration::class, [new Statement(NetteRequestFetcher::class)]),
			new Statement(TransactionIntegration::class),
			// Nette
			new Statement(NetteApplicationIntegration::class),
			new Statement(NetteSecurityIntegration::class),
			new Statement(NetteSessionIntegration::class),
			new Statement(ExtraIntegration::class, [[]]),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildClientBuilderOptions(): array
	{
		$clientBuilder = $this->getConfig()->clientBuilder;

		$types = [
			'representationSerializer' => RepresentationSerializerInterface::class,
			'logger' => LoggerInterface::class,
			'transport' => TransportInterface::class,
		];

		foreach ($types as $key => $type) {
			if (isset($clientBuilder[$key])) {
				$clientBuilder[$key] = $this->toStatement($clientBuilder[$key], sprintf('clientBuilder › %s', $key), $type);
			}
		}

		return $clientBuilder;
	}

	/**
	 * Converts class name (Foo) to statement, service references (@foo) and statements (Foo(bar))
	 * are kept as they are and resolved by the DI container
	 *
	 * @param class-string $type
	 */
	private function toStatement(mixed $value, string $path, string $type): Statement|Reference|string
	{
		$class = $value instanceof Statement ? $value->getEntity() : $value;

		// Class name is known at compile time, service type is checked at runtime by Sentry::register() or ClientBuilder
		if (is_string($class) && !str_starts_with($class, '@') && class_exists($class) && !is_a($class, $type, true)) {
			throw new InvalidConfigurationException(sprintf(
				"The item '%s › %s' expects to be %s, '%s' given.",
				$this->name,
				$path,
				$type,
				$class
			));
		}

		if ($value instanceof Statement || $value instanceof Reference) {
			return $value;
		}

		if (is_string($value) && str_starts_with($value, '@')) {
			return $value;
		}

		if (is_string($value) && class_exists($value)) {
			return new Statement($value);
		}

		throw new InvalidConfigurationException(sprintf(
			"The item '%s › %s' expects to be class name, service reference or statement, %s given.",
			$this->name,
			$path,
			is_string($value) ? sprintf("'%s'", $value) : get_debug_type($value)
		));
	}

}
