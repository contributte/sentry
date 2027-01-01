<?php declare(strict_types = 1);

use Contributte\Sentry\DI\SentryExtension;
use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Integration\ExtraIntegration;
use Contributte\Sentry\Integration\NetteApplicationIntegration;
use Contributte\Sentry\Integration\NetteRequestFetcher;
use Contributte\Sentry\Integration\NetteSecurityIntegration;
use Contributte\Sentry\Integration\NetteSessionIntegration;
use Contributte\Sentry\Tracy\MultiLogger;
use Contributte\Sentry\Tracy\SentryLogger;
use Contributte\Tester\Toolkit;
use Contributte\Tester\Utils\ContainerBuilder;
use Contributte\Tester\Utils\Neonkit;
use Nette\Bridges\HttpDI\HttpExtension;
use Nette\DI\Compiler;
use Nette\DI\InvalidConfigurationException;
use Nette\DI\ServiceCreationException;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Psr\Log\NullLogger;
use Sentry\ClientInterface;
use Sentry\Integration\DedupeIntegration;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\Integration\FrameContextifierIntegration;
use Sentry\Integration\ModulesIntegration;
use Sentry\Integration\RequestIntegration;
use Sentry\Integration\TransactionIntegration;
use Sentry\NoOpClient;
use Sentry\SentrySdk;
use Tester\Assert;
use Tester\Environment;
use Tests\Fixtures\CustomSecurityIntegration;
use Tests\Fixtures\DummyRepresentationSerializer;
use Tests\Fixtures\DummyTransport;
use Tracy\Bridges\Nette\TracyExtension;
use Tracy\Debugger;
use Tracy\ILogger;
use Tracy\Logger;

require_once __DIR__ . '/../../bootstrap.php';

if (!class_exists('Nette\DI\Definitions\ServiceDefinition')) {
	Environment::skip('Require Nette 3');
}

Toolkit::setUp(function (): void {
	SentrySdk::init();
	Debugger::setLogger(new Logger(null));
});

function readProperty(object $object, string $property): mixed
{
	return (new ReflectionProperty($object, $property))->getValue($object);
}

// Basic
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true

					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::count(3, $container->findByType(ILogger::class));
	Assert::type(MultiLogger::class, $container->getByType(ILogger::class));
	Assert::count(12, SentrySdk::getClient()->getOptions()->getIntegrations());
});

// No client setup
Toolkit::test(function (): void {
	Assert::exception(static function (): void {
		$container = ContainerBuilder::of()
			->withCompiler(function (Compiler $compiler): void {
				$compiler->addExtension('tracy', new TracyExtension());
				$compiler->addExtension('sentry', new SentryExtension());
				$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
			'));
			})
			->build();

		call_user_func([$container, 'initialize']);
	}, LogicalException::class, 'Missing Sentry DSN config');
});

// Default integrations
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$integrations = array_map(
		static fn (object $integration): string => $integration::class,
		SentrySdk::getClient()->getOptions()->getIntegrations()
	);

	Assert::same([
		EnvironmentIntegration::class,
		ErrorListenerIntegration::class,
		ExceptionListenerIntegration::class,
		FatalErrorListenerIntegration::class,
		FrameContextifierIntegration::class,
		ModulesIntegration::class,
		RequestIntegration::class,
		TransactionIntegration::class,
		NetteApplicationIntegration::class,
		NetteSecurityIntegration::class,
		NetteSessionIntegration::class,
		ExtraIntegration::class,
	], $integrations);

	// Default RequestIntegration uses Nette request (lazily, only if created)
	$fetcher = readProperty(SentrySdk::getClient()->getIntegration(RequestIntegration::class), 'requestFetcher');
	Assert::type(NetteRequestFetcher::class, $fetcher);
	Assert::null(readProperty($fetcher, 'source')); // container of the active client
	Assert::same($container, (new ReflectionProperty(NetteRequestFetcher::class, 'containers'))->getValue()[SentrySdk::getClient()]->get());
});

// Enable is string
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: "true"
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::equal('12345678', SentrySdk::getClient()->getOptions()->getDsn()->getProjectId());
});
// Enable is invalid
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: []
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › enable' expects to be bool, array given."
	);
});

// No default integrations
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					integrations: false

					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- Contributte\Sentry\Integration\ExtraIntegration([
								version: 1.2.3
							])
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::count(1, SentrySdk::getClient()->getOptions()->getIntegrations());
});

// Merge integrations
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true

					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- Contributte\Sentry\Integration\ExtraIntegration([
								version: 1.2.3
							])
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::count(12, SentrySdk::getClient()->getOptions()->getIntegrations());
});

// Subclass of a default integration replaces it, otherwise the default one would send full IP address
Toolkit::test(function (): void {
	$definitions = [
		'- Tests\Fixtures\CustomSecurityIntegration(anonymizeIp: true)',
		'- @customSecurityIntegration',
	];

	foreach ($definitions as $definition) {
		$transport = new DummyTransport();
		$container = ContainerBuilder::of()
			->withCompiler(function (Compiler $compiler) use ($definition): void {
				$compiler->addExtension('http', new HttpExtension(false));
				$compiler->addExtension('tracy', new TracyExtension());
				$compiler->addExtension('sentry', new SentryExtension());
				$compiler->addConfig(Neonkit::load('
					services:
						transport:
							type: Sentry\Transport\TransportInterface
							imported: true
						customSecurityIntegration:
							create: Tests\Fixtures\CustomSecurityIntegration(anonymizeIp: true)
							autowired: false

					sentry:
						enable: true

						client:
							dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
							integrations:
								' . $definition . '

						clientBuilder:
							transport: @transport
				'));
			})
			->build();
		$container->addService('transport', $transport);
		$container->removeService('http.request');
		$container->addService('http.request', new Request(new UrlScript('https://example.com/'), remoteAddress: '203.0.113.195'));
		call_user_func([$container, 'initialize']);

		$classes = array_map(get_class(...), SentrySdk::getClient()->getOptions()->getIntegrations());
		Assert::contains(CustomSecurityIntegration::class, $classes);
		Assert::notContains(NetteSecurityIntegration::class, $classes);
		Assert::count(12, $classes);

		SentrySdk::getClient()->captureMessage('foo');
		Assert::count(1, $transport->events);
		Assert::same('203.0.113.0', $transport->events[0]->getUser()?->getIpAddress());
		Assert::notContains('203.0.113.195', serialize([$transport->events[0]->getUser(), $transport->events[0]->getRequest()]));
	}
});

// Test client has custom logger
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					customLogger: Psr\Log\NullLogger()

				sentry:
					enable: true

					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"

					clientBuilder:
						logger: @customLogger
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);
	Assert::same($container->getService('customLogger'), SentrySdk::getClient()->getOptions()->getLogger());
});

// Configure Nette integrations
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('http', new HttpExtension(true));
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					integrations: false

					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- Contributte\Sentry\Integration\NetteSecurityIntegration(anonymizeIp: true)
							- Sentry\Integration\RequestIntegration(Contributte\Sentry\Integration\NetteRequestFetcher(@Nette\Http\IRequest))
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$integrations = SentrySdk::getClient()->getOptions()->getIntegrations();
	Assert::count(2, $integrations);
	Assert::type(NetteSecurityIntegration::class, $integrations[0]);
	Assert::type(RequestIntegration::class, $integrations[1]);
});

// Disabled by default
Toolkit::test(function (): void {
	$tracyLogger = Debugger::getLogger();

	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::false($container->hasService('sentry.multiLogger'));
	Assert::false($container->hasService('sentry.sentryLogger'));
	Assert::count(1, $container->findByType(ILogger::class));
	Assert::false($container->getByType(ILogger::class) instanceof MultiLogger);
	Assert::type(NoOpClient::class, SentrySdk::getClient());
	Assert::same($tracyLogger, Debugger::getLogger());
});

// Disabled by string
Toolkit::test(function (): void {
	foreach (['false', '0', 'off', 'no'] as $value) {
		$container = ContainerBuilder::of()
			->withCompiler(function (Compiler $compiler) use ($value): void {
				$compiler->addExtension('tracy', new TracyExtension());
				$compiler->addExtension('sentry', new SentryExtension());
				$compiler->addConfig([
					'sentry' => [
						'enable' => $value,
						'client' => ['dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678'],
					],
				]);
			})
			->build();

		call_user_func([$container, 'initialize']);

		Assert::false($container->hasService('sentry.multiLogger'), $value);
		Assert::type(NoOpClient::class, SentrySdk::getClient(), $value);
	}
});

// Loggers wiring
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$multiLogger = $container->getService('sentry.multiLogger');
	$sentryLogger = $container->getService('sentry.sentryLogger');
	$tracyLogger = $container->getService('tracy.logger');

	Assert::type(MultiLogger::class, $multiLogger);
	Assert::type(SentryLogger::class, $sentryLogger);
	Assert::same([$sentryLogger, $tracyLogger], readProperty($multiLogger, 'loggers'));

	// Only multi logger is autowired
	Assert::same([], $container->findAutowired(SentryLogger::class));
	Assert::same(['sentry.multiLogger'], $container->findAutowired(ILogger::class));

	// Multi logger is used by Tracy
	Assert::same($multiLogger, Debugger::getLogger());

	// Default logger options
	Assert::true(readProperty($sentryLogger, 'captureMessages'));
	Assert::same([ILogger::WARNING, ILogger::ERROR, ILogger::EXCEPTION, ILogger::CRITICAL], readProperty($sentryLogger, 'captureLevels'));
});

// Logger options
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					logger:
						captureMessages: false
						captureLevels: [info, debug]
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$sentryLogger = $container->getService('sentry.sentryLogger');
	Assert::false(readProperty($sentryLogger, 'captureMessages'));
	Assert::same([ILogger::INFO, ILogger::DEBUG], readProperty($sentryLogger, 'captureLevels'));
});

// Invalid logger options
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					logger:
						captureLevels: info
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry%a%captureLevels' expects to be null or list, 'info' given."
	);
});

// Client builder with class names
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						representationSerializer: Tests\Fixtures\DummyRepresentationSerializer
						logger: Psr\Log\NullLogger()
						transport: Tests\Fixtures\DummyTransport
						sdkIdentifier: sentry.php.nette
						sdkVersion: 1.2.3
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$client = SentrySdk::getClient();
	$frameBuilder = readProperty($client->getStacktraceBuilder(), 'frameBuilder');

	Assert::type(DummyRepresentationSerializer::class, readProperty($frameBuilder, 'representationSerializer'));
	Assert::type(NullLogger::class, $client->getOptions()->getLogger());
	Assert::type(DummyTransport::class, readProperty($client, 'transport'));
	Assert::same('sentry.php.nette', readProperty($client, 'sdkIdentifier'));
	Assert::same('1.2.3', readProperty($client, 'sdkVersion'));
});

// Client builder with services
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					serializer: Tests\Fixtures\DummyRepresentationSerializer
					transport: Tests\Fixtures\DummyTransport

				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						representationSerializer: @serializer
						transport: @transport
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$client = SentrySdk::getClient();
	$frameBuilder = readProperty($client->getStacktraceBuilder(), 'frameBuilder');

	Assert::same($container->getService('serializer'), readProperty($frameBuilder, 'representationSerializer'));
	Assert::same($container->getService('transport'), readProperty($client, 'transport'));
});

// Client options are passed to client
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						environment: testing
						release: 1.0.0
						sample_rate: 0.5
						data_collection:
							user_info: false
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$options = SentrySdk::getClient()->getOptions();
	Assert::same('testing', $options->getEnvironment());
	Assert::same('1.0.0', $options->getRelease());
	Assert::same(0.5, $options->getSampleRate());
	Assert::false($options->getDataCollection()->shouldCollectUserInfo());
});

// Integrations as services
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('http', new HttpExtension(true));
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					extraIntegration: Contributte\Sentry\Integration\ExtraIntegration([version: 1.2.3])

				sentry:
					enable: true
					integrations: false
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- @extraIntegration
							- @Contributte\Sentry\Integration\ExtraIntegration
							- Sentry\Integration\RequestIntegration(Contributte\Sentry\Integration\NetteRequestFetcher(@http.request))
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$integrations = SentrySdk::getClient()->getOptions()->getIntegrations();
	Assert::count(3, $integrations);
	Assert::same($container->getService('extraIntegration'), $integrations[0]);
	Assert::same($container->getService('extraIntegration'), $integrations[1]);

	$fetcher = readProperty($integrations[2], 'requestFetcher');
	Assert::same($container->getService('http.request'), readProperty($fetcher, 'source'));
});

// Service references in client options (callables)
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					transport: Tests\Fixtures\DummyTransport

				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						before_send: [@transport, send]
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$beforeSend = SentrySdk::getClient()->getOptions()->getBeforeSendCallback();
	Assert::type('array', $beforeSend);
	Assert::same($container->getService('transport'), $beforeSend[0]);
	Assert::same('send', $beforeSend[1]);
});

// Service factory method reference in client builder
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					transportFactory: Tests\Fixtures\DummyTransportFactory

				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						transport: @transportFactory::create()
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::type(DummyTransport::class, readProperty(SentrySdk::getClient(), 'transport'));
});

// Client service
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	Assert::same(SentrySdk::getClient(), $container->getService('sentry.client'));
	Assert::same([], $container->findAutowired(ClientInterface::class));
});

// Integration as class name
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					integrations: false
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- Contributte\Sentry\Integration\NetteApplicationIntegration
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$integrations = SentrySdk::getClient()->getOptions()->getIntegrations();
	Assert::count(1, $integrations);
	Assert::type(NetteApplicationIntegration::class, $integrations[0]);
});

// Invalid integration
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- Foo\NotExistingIntegration
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › client › integrations › 0' expects to be class name, service reference or statement, 'Foo\\NotExistingIntegration' given."
	);
});

// Invalid integrations
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations: foo
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › client › integrations' expects to be array|Nette\\DI\\Definitions\\Statement|Nette\\DI\\Definitions\\Reference, 'foo' given."
	);
});

// Missing service is detected during compilation
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						transport: @missingTransport
			'));
				})
				->build();
		},
		ServiceCreationException::class,
		'%a%missingTransport%a%'
	);
});

// Integration of invalid type
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- stdClass
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › client › integrations › 0' expects to be Sentry\\Integration\\IntegrationInterface, 'stdClass' given."
	);
});

// Integration service of invalid type
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					notIntegration: stdClass

				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations:
							- @notIntegration
			'));
		})
		->build();

	Assert::exception(
		static fn () => call_user_func([$container, 'initialize']),
		LogicalException::class,
		'Sentry integration "0" must implement Sentry\Integration\IntegrationInterface, stdClass given'
	);
});

// Client builder service of invalid type
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						transport: Tests\Fixtures\DummyRepresentationSerializer
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › clientBuilder › transport' expects to be Sentry\\Transport\\TransportInterface, 'Tests\\Fixtures\\DummyRepresentationSerializer' given."
	);
});

// Unknown client builder option
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
					clientBuilder:
						transports: Tests\Fixtures\DummyTransport
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"Unexpected item 'sentry › clientBuilder › transports', did you mean 'transport'?"
	);
});

// Integrations callable
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('tracy', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				services:
					integrationsFilter: Tests\Fixtures\IntegrationsFilter

				sentry:
					enable: true
					integrations: false
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations: Closure::fromCallable([@integrationsFilter, withoutDedupe])
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$client = SentrySdk::getClient();
	Assert::null($client->getIntegration(DedupeIntegration::class));
	Assert::notNull($client->getIntegration(EnvironmentIntegration::class));
});

// Integrations callable with default integrations
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('tracy', new TracyExtension());
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				services:
					integrationsFilter: Tests\Fixtures\IntegrationsFilter

				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
						integrations: Closure::fromCallable([@integrationsFilter, withoutDedupe])
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"The item 'sentry › client › integrations' can be a callable only if default integrations are disabled ('sentry › integrations: false')."
	);
});

// Tracy extension with custom name
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('debugger', new TracyExtension());
			$compiler->addExtension('sentry', new SentryExtension());
			$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
		})
		->build();

	call_user_func([$container, 'initialize']);

	$multiLogger = $container->getService('sentry.multiLogger');
	Assert::same([$container->getService('sentry.sentryLogger'), $container->getService('debugger.logger')], readProperty($multiLogger, 'loggers'));
	Assert::same(['sentry.multiLogger'], $container->findAutowired(ILogger::class));
});

// Missing Tracy extension
Toolkit::test(function (): void {
	Assert::exception(
		static function (): void {
			ContainerBuilder::of()
				->withCompiler(function (Compiler $compiler): void {
					$compiler->addExtension('sentry', new SentryExtension());
					$compiler->addConfig(Neonkit::load('
				sentry:
					enable: true
					client:
						dsn: "https://fakefakefake@fakefake.ingest.sentry.io/12345678"
			'));
				})
				->build();
		},
		InvalidConfigurationException::class,
		"Extension 'sentry' requires exactly one Tracy logger service (Tracy\\ILogger), none found.%a%"
	);
});
