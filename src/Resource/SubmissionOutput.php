<?php

declare(strict_types=1);

namespace App\Resource;

use ApiPlatform\Metadata\ApiProperty;
use App\OpenApi\OpenApiSchemas;

#[ApiProperty(property: 'value', description: self::VALUE_DESCRIPTION . ': the number of submissions, or their breakdown', schema: OpenApiSchemas::STAT_VALUE)]
final class SubmissionOutput extends AbstractStatResource
{}
