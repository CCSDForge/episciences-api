<?php

declare(strict_types=1);

namespace App\Resource;

use ApiPlatform\Metadata\ApiProperty;
use App\OpenApi\OpenApiSchemas;

#[ApiProperty(property: 'value', description: self::VALUE_DESCRIPTION . ': the number of submissions (with `withDetails`, their breakdown is in `details`)', schema: OpenApiSchemas::STAT_COUNT)]
final class SubmissionOutput extends AbstractStatResource
{}
