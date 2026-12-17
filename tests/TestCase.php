<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests run against the dedicated `devrank_test` database (phpunit.xml),
     * never the dev database. Feature tests use RefreshDatabase.
     */
}
