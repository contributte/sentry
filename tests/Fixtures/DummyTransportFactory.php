<?php declare(strict_types = 1);

namespace Tests\Fixtures;

class DummyTransportFactory
{

	public function create(): DummyTransport
	{
		return new DummyTransport();
	}

}
