<?php declare(strict_types = 1);

use Contributte\Sentry\Utils\Helpers;
use Contributte\Tester\Toolkit;
use Contributte\Tester\Utils\ContainerBuilder;
use Contributte\Tester\Utils\Neonkit;
use Nette\Bridges\HttpDI\HttpExtension;
use Nette\DI\Compiler;
use Nette\Http\IRequest;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Sentry\Severity;
use Tester\Assert;
use Tests\Fixtures\ServiceContainer;
use Tracy\ILogger;

require_once __DIR__ . '/../../bootstrap.php';

// Map Tracy level to Sentry severity
Toolkit::test(function (): void {
	Assert::equal(Severity::debug(), Helpers::mapSeverity(ILogger::DEBUG));
	Assert::equal(Severity::info(), Helpers::mapSeverity(ILogger::INFO));
	Assert::equal(Severity::warning(), Helpers::mapSeverity(ILogger::WARNING));
	Assert::equal(Severity::error(), Helpers::mapSeverity(ILogger::ERROR));
	Assert::equal(Severity::fatal(), Helpers::mapSeverity(ILogger::EXCEPTION));
	Assert::equal(Severity::fatal(), Helpers::mapSeverity(ILogger::CRITICAL));
	Assert::equal(Severity::info(), Helpers::mapSeverity('custom'));
});

// Only created services are returned
Toolkit::test(function (): void {
	$request = new Request(new UrlScript('https://example.com/'));

	Assert::same($request, Helpers::getCreatedService(new ServiceContainer(['request' => $request]), IRequest::class));
	Assert::null(Helpers::getCreatedService(new ServiceContainer([IRequest::class . '#request' => null]), IRequest::class));
	Assert::null(Helpers::getCreatedService(new ServiceContainer([]), IRequest::class));
});

// Service is not created by real container
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('http', new HttpExtension(true));
		})
		->build();

	Assert::null(Helpers::getCreatedService($container, IRequest::class));
	Assert::false($container->isCreated('http.request'));

	$request = $container->getByType(IRequest::class);
	Assert::same($request, Helpers::getCreatedService($container, IRequest::class));
});

// Service without autowiring is not returned
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('http', new HttpExtension(true));
			$compiler->addConfig(Neonkit::load('
				services:
					upstream:
						factory: Nette\Http\Request(Nette\Http\UrlScript("https://upstream.example.com/"))
						autowired: false
			'));
		})
		->build();

	$container->getService('upstream');

	Assert::null(Helpers::getCreatedService($container, IRequest::class));
});
