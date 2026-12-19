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
			'client' => Expect::structure([
				// List of integrations or callable, which filters SDK default integrations, e.g. Closure::fromCallable([@filter, integrations])
				'integrations' => Expect::anyOf(
					Expect::arrayOf(Helpers::expectService(IntegrationInterface::class)),
					Expect::type(Statement::class),
					Expect::type(Reference::class),
				),
			])->otherItems()->skipDefaults()->castTo('array'),
			'clientBuilder' => Expect::structure([
				'representationSerializer' => Helpers::expectService(RepresentationSerializerInterface::class),
				'logger' => Helpers::expectService(LoggerInterface::class),
				'sdkIdentifier' => Expect::string(),
				'sdkVersion' => Expect::string(),
				'transport' => Helpers::expectService(TransportInterface::class),
			])->skipDefaults()->castTo('array'),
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
		$client = $config->client;

		if ($config->integrations) {
			$integrations = $client['integrations'] ?? [];

			if (!is_array($integrations)) {
				throw new InvalidConfigurationException(sprintf(
					"The item '%s › client › integrations' can be a callable only if default integrations are disabled ('%s › integrations: false').",
					$this->name,
					$this->name
				));
			}

			// User integrations of the same class take precedence (the SDK keeps the first one)
			$client['integrations'] = [
				...$integrations,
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

		$builder->addDefinition($this->prefix('multiLogger'))
			->setFactory(MultiLogger::class);

		$sentryLogger = $builder->addDefinition($this->prefix('sentryLogger'))
			->setFactory(SentryLogger::class)
			->addSetup('setCaptureMessages', [$config->logger->captureMessages])
			->setAutowired(false);

		$builder->addDefinition($this->prefix('client'))
			->setType(ClientInterface::class)
			->setFactory([Sentry::class, 'register'], [['client' => $client, 'clientBuilder' => $config->clientBuilder]])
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

}
