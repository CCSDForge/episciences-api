<?php

namespace App\Entity;

use App\OpenApi\OpenApiSchemas;
use App\OpenApi\QueryParameters;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Symfony\Component\Validator\Constraints\Type;
use App\Metadata\SingleValueQueryParametersResourceMetadataCollectionFactory;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use App\AppConstants;
use App\Repository\NewsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;


#[ORM\Table(name: self::TABLE)]
#[ORM\Index(columns: ['uid'], name: 'uid')]
#[ORM\Entity(repositoryClass: NewsRepository::class)]

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/news/',
            openapi: new OpenApiOperation(
                summary: 'List of News',
                description: 'Retrieve a list of news published by the journals, sorted in descending order of creation (most recent first). Can be filtered by the year of creation.',
                parameters: [
                    new Parameter(name: 'year[]', in: 'query', description: 'Year(s) of creation', schema: QueryParameters::INTEGERS),
                ]
            ),
            order: ['date_creation' => AppConstants::ORDER_DESC],
            normalizationContext: [
                'groups' => ['read:News:Collection']
            ],
            parameters: [
                // A single journal code: a list is rejected with a 422, as the other parameters of a single value
                'rvcode' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'rvcode',
                    constraints: [new Type('string')],
                    extraProperties: [SingleValueQueryParametersResourceMetadataCollectionFactory::SINGLE_VALUE => true],
                ),
            ],
        ),
        new Get(
            uriTemplate: '/news/{id}',
            openapi: new OpenApiOperation(
                summary: 'Single News',
                description: 'Retrieve a single news item by replacing {id} with the news identifier',
            ),
            normalizationContext: [
                'groups' => ['read:News']
            ],
        ),
    ],
)]

class News
{
    public const TABLE = 'news';
    public const string VISIBILITY_PUBLIC = 'public';
    public const string VISIBILITY_PRIVATE = 'private';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[ApiProperty(identifier: true)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'news')]
    #[ORM\JoinColumn(name: 'UID', referencedColumnName: 'UID', nullable: false)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    // Public: embedded without IRI (screen name only)
    #[ApiProperty(genId: false, description: 'User who created the news (embedded user information: screen name)')]
    private ?User $creator = null;

    #[ORM\Column(nullable: true)]
    private ?int $legacy_id = null;
    #[ORM\Column(name: 'code', length: 100, nullable: false, options: ['comment' => 'Journal code rvcode'])]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'Code of the journal the news belongs to (e.g. "epijinfo")')]
    private ?string $rvcode = null;

    #[ORM\Column(name: 'uid', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    private ?int $uid = null;

    #[ORM\Column(name: 'title', type: \Doctrine\DBAL\Types\Types::JSON, nullable: false, options: ['comment' => 'Page title'])]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'News title translated by language code', schema: OpenApiSchemas::TRANSLATED_TEXT)]
    private array $title = [];

    #[ORM\Column(name: 'content', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'Full news content (HTML), translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $content = null;

    #[ORM\Column(nullable: true)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'External link associated with the news, translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $link = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'Date the news was created', openapiContext: ['example' => '2024-01-15T10:30:00+00:00'])]
    private ?\DateTimeInterface $date_creation = null;

    #[ORM\Column(name: 'date_updated', type: Types::DATETIME_MUTABLE)]
    #[groups(
        ['read:News', 'read:News:Collection']
    )]
    #[ApiProperty(description: 'Date the news was last updated', openapiContext: ['example' => '2024-01-15T10:30:00+00:00'])]
    private ?\DateTimeInterface $date_updated = null;

    /**
     * MySQL ENUM column maintained by Episciences (`visibility_enum`: "public" or "private"),
     * which replaces the former JSON `visibility` column. Still returned as a one-item array.
     */
    #[ORM\Column(name: 'visibility_enum', length: 7, nullable: true, options: ['default' => self::VISIBILITY_PUBLIC])]
    #[groups(
        ['read:News']
    )]
    #[ApiProperty(description: 'Audience of the news: ["public"] or ["private"]', schema: ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => [self::VISIBILITY_PUBLIC, self::VISIBILITY_PRIVATE]], 'example' => ['public']])]
    private ?string $visibility = self::VISIBILITY_PUBLIC;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLegacyId(): ?int
    {
        return $this->legacy_id;
    }

    public function setLegacyId(?int $legacy_id): static
    {
        $this->legacy_id = $legacy_id;

        return $this;
    }

    public function getRvcode(): ?string
    {
        return $this->rvcode;
    }

    public function setRvcode(string $rvcode): static
    {
        $this->rvcode = $rvcode;

        return $this;
    }

    public function getUid(): ?int
    {
        return $this->uid;
    }

    public function setUid(int $uid): static
    {
        $this->uid = $uid;

        return $this;
    }

    public function getDateCreation(): ?\DateTimeInterface
    {
        return $this->date_creation;
    }

    public function setDateCreation(?\DateTimeInterface $date_creation): static
    {
        $this->date_creation = $date_creation;

        return $this;
    }

    public function getDateUpdated(): ?\DateTimeInterface
    {
        return $this->date_updated;
    }

    public function setDateUpdated(\DateTimeInterface $date_updated): static
    {
        $this->date_updated = $date_updated;

        return $this;
    }

    public function getTitle(): array
    {
        return $this->title;
    }

    public function setTitle(array $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getContent(): ?array
    {
        return $this->content;
    }

    public function setContent(?array $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getLink(): ?array
    {
        return $this->link;
    }

    public function setLink(?array $link): static
    {
        $this->link = $link;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getVisibility(): array
    {
        return $this->visibility === null ? [] : [$this->visibility];
    }

    public function setVisibility(?string $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC;
    }

    public function getCreator(): ?User
    {
        return $this->creator;
    }

    public function setCreator(?User $creator): static
    {
        $this->creator = $creator;

        return $this;
    }
}
