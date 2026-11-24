<?php

namespace Tests\Unit\Domain;

use App\Domain\ValueObjects\OrchidName;
use PHPUnit\Framework\TestCase;

class OrchidNameSearchTest extends TestCase
{
    public function test_it_normalizes_the_documented_abbreviation_and_punctuation(): void
    {
        self::assertSame('dendrobium nobile', OrchidName::normalize("  DEN.\tNOBILE. "));
        self::assertSame('dendrobium nobile', OrchidName::normalize('Dendrobium nobile'));
        self::assertSame('dendrobium nobile', OrchidName::normalize('Den.nobile'));
        self::assertSame('denison nobile', OrchidName::normalize('Denison nobile'));
    }
}
