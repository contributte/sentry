<?php declare(strict_types = 1);

namespace Contributte\Sentry\DI;

use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\Statement;
use Nette\Schema\Context;
use Nette\Schema\Expect;
use Nette\Schema\Message;
use Nette\Schema\Schema;

final class Helpers
{

	/**
	 * Expects class name (Foo), service reference (@foo) or statement (Foo(bar)) of the given type
	 *
	 * @param class-string $type
	 */
	public static function expectService(string $type): Schema
	{
		return Expect::anyOf(Expect::string(), Expect::type(Statement::class), Expect::type(Reference::class))
			->transform(static fn (mixed $value, Context $context): Statement|Reference|string|null => self::toStatement($value, $type, $context));
	}

	/**
	 * Converts class name (Foo) to statement, service references (@foo) and statements (Foo(bar))
	 * are kept as they are and resolved by the DI container
	 *
	 * @param class-string $type
	 */
	public static function toStatement(mixed $value, string $type, Context $context): Statement|Reference|string|null
	{
		if ($value instanceof Reference || (is_string($value) && str_starts_with($value, '@'))) {
			return $value;
		}

		if (!$value instanceof Statement && (!is_string($value) || !class_exists($value))) {
			$context->addError(sprintf('The %%label%% %%path%% expects to be class name, service reference or statement, %s given.', is_string($value) ? sprintf("'%s'", $value) : get_debug_type($value)), Message::TypeMismatch);

			return null;
		}

		$class = $value instanceof Statement ? $value->getEntity() : $value;

		// Class name is known at compile time, service type is checked at runtime by Sentry::register() or ClientBuilder
		if (is_string($class) && !str_starts_with($class, '@') && class_exists($class) && !is_a($class, $type, true)) {
			$context->addError(sprintf("The %%label%% %%path%% expects to be %s, '%s' given.", $type, $class), Message::TypeMismatch);

			return null;
		}

		return is_string($value) ? new Statement($value) : $value;
	}

}
