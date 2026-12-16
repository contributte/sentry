<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Sentry\Serializer\RepresentationSerializerInterface;

class DummyRepresentationSerializer implements RepresentationSerializerInterface
{

	/**
	 * @param mixed $value
	 * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
	 */
	public function representationSerialize($value): mixed
	{
		return $value;
	}

}
