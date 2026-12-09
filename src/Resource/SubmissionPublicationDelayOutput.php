<?php

declare(strict_types=1);

namespace App\Resource;

use ApiPlatform\Metadata\ApiProperty;
use App\OpenApi\OpenApiSchemas;

#[ApiProperty(property: 'value', description: self::VALUE_DESCRIPTION . ': the delay between the submission and the publication', schema: OpenApiSchemas::STAT_DELAY)]
final class SubmissionPublicationDelayOutput extends AbstractStatResource
{}
