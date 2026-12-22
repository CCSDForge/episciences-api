<?php

namespace App\Entity;

use App\OpenApi\OpenApiSchemas;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use App\AppConstants;
use App\OpenApi\OpenApiFactory;
use App\Repository\SectionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints\Choice;
use App\OpenApi\QueryParameters;

/**
 * Section
 */
#[ORM\Table(name: self::TABLE)]
#[ORM\Index(columns: ['RVID'], name: 'FK_CONFID_idx')]
#[ORM\Index(columns: ['POSITION'], name: 'POSITION')]
#[ORM\Entity(repositoryClass: SectionRepository::class)]
#[ApiResource(
    operations: [

        new Get(
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['sections_volumes']],
                summary: 'Consult a particular Section',
                description: 'Consult a particular Section, including its papers, by its identifier (sid). A section without published paper returns a 404, as it is not listed; with a token, the users who manage it (editorial secretaries of its journal and roles above, editors assigned to it) still open it. ' . self::TOKEN_ACCESS_DESCRIPTION,
                parameters: [
                    new Parameter(name: 'rvcode', in: 'query', description: QueryParameters::JOURNAL_CODE_DESCRIPTION, schema: QueryParameters::STRING), // the section must belong to this journal
                    new Parameter(name: self::PAPERS_PARAM, in: 'query', description: self::PAPERS_PARAM_DESCRIPTION, schema: QueryParameters::BOOLEAN),
                ],
            ),

            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0]],
            ],
            parameters: [
                self::PAPERS_PARAM => new QueryParameter(schema: QueryParameters::BOOLEAN, constraints: [new Choice(choices: QueryParameters::BOOLEAN_VALUES)]),
            ],


        ),
        new GetCollection(
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['sections_volumes']],
                summary: 'Sections list',
                description: 'List the sections of the journals, optionally filtered by journal code (rvcode). ' . self::TOKEN_ACCESS_DESCRIPTION,
                parameters: [
                    new Parameter(name: 'rvcode', in: 'query', description: QueryParameters::JOURNAL_CODE_DESCRIPTION, schema: QueryParameters::STRING),
                    new Parameter(name: self::PAPERS_PARAM, in: 'query', description: self::PAPERS_PARAM_DESCRIPTION, schema: QueryParameters::BOOLEAN),
                ],

            ),
            order: ['rvid' => AppConstants::ORDER_DESC, 'position' => AppConstants::ORDER_ASC, 'sid' => AppConstants::ORDER_ASC],
            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0]],
            ],
            parameters: [
                self::PAPERS_PARAM => new QueryParameter(schema: QueryParameters::BOOLEAN, constraints: [new Choice(choices: QueryParameters::BOOLEAN_VALUES)]),
            ],

        ),


    ]
)]
class Section extends AbstractVolumeSection implements EntityIdentifierInterface
{
    public const TABLE = 'SECTION';
    public const DEFAULT_URI_TEMPLATE = '/sections{._format}';
    /**
     * @var int
     */
    #[ORM\Column(name: 'SID', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],
            'read:Boards'
        ]

    )]
    #[ApiProperty(description: 'Identifier of the section')]
    private int $sid;

    /**
     * @var int
     */
    #[ORM\Column(name: 'RVID', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],
        ]

    )]
    #[ApiProperty(description: 'Identifier of the journal (review) the section belongs to')]
    private int $rvid;

    /**
     * @var int
     */
    #[ORM\Column(name: 'POSITION', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],
        ]

    )]
    #[ApiProperty(description: 'Position of the section in the journal (ordering)')]
    private int $position;

    #[ORM\Column(name: 'titles', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],
            'read:Boards'
        ]

    )]
    #[ApiProperty(description: 'Titles of the section translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $titles = null;

    #[ORM\Column(name: 'descriptions', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Descriptions of the section translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $descriptions = null;

    #[ORM\OneToMany(mappedBy: 'section', targetEntity: Paper::class)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],

        ]

    )]
    #[ApiProperty(description: 'Papers of the section, the latest published first (then the latest version), the unpublished ones last')]
    private Collection $papers;
    #[ORM\OneToMany(mappedBy: 'section', targetEntity: SectionSetting::class)]
    #[ApiProperty(security: Review::SETTINGS_SECURITY)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['section']['collection']['read'][0],

        ]

    )]
    private Collection $settings;

    public function __construct(array $options = [])
    {
        parent::__construct($options);

        $this->papers = new ArrayCollection();
        $this->settings = new ArrayCollection();
    }


    public function getRvid(): ?int
    {
        return $this->rvid;
    }

    public function setRvid(int $rvid): self
    {
        $this->rvid = $rvid;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getTitles(): ?array
    {
        return $this->titles;
    }

    public function setTitles(?array $titles = null): self
    {
        $this->titles = $titles;
        return $this;
    }

    public function getDescriptions(): ?array
    {
        return $this->descriptions;
    }

    public function setDescriptions(?array $descriptions = null): self
    {
        $this->descriptions = $descriptions;
        return $this;
    }

    public function addPaper(Paper $paper): self
    {
        if (!$this->papers->contains($paper)) {
            $this->papers->add($paper);
            $paper->setSection($this);
        }

        return $this;
    }

    public function removePaper(Paper $paper): self
    {
        // set the owning side to null (unless already changed)
        if ($this->papers->removeElement($paper) && $paper->getSection() === $this) {
            $paper->setSection(null);
        }

        return $this;
    }

    /**
     * Papers of the section without their obsolete versions (replaced by a later version of the same paper), as the
     * papers of the volumes (VolumeRepository) and Episciences (Episciences_Volume::getSortedPapersFromVolume()):
     * the previous versions of a paper are read through the paper itself (GET /api/papers/?paperid=).
     *
     * Filtered here rather than in the query: the papers are joined by the eager loading of API Platform, after
     * AppQueryItemCollectionExtension, and a WHERE condition on them would also leave out the sections without
     * papers or with obsolete versions only, which Episciences lists.
     *
     * Sorted here too: the joined papers have no order (the association has none and the query only sorts the
     * sections), so MySQL could return them in any order. Unlike the volumes, the sections have no position: the
     * papers are listed as in Episciences (Episciences_Section::loadIndexedPapers()), the latest published first,
     * then the latest version (docid); the unpublished papers, without publication date, last.
     *
     * @return \Doctrine\Common\Collections\Collection<int, \App\Entity\Paper>
     */
    public function getPapers(): Collection
    {
        $papers = $this->papers->filter(static fn(Paper $paper): bool => $paper->getStatus() !== Paper::STATUS_OBSOLETE)->toArray();

        usort($papers, static fn(Paper $a, Paper $b): int => [$b->getPublicationDate() !== null, $b->getPublicationDate(), $b->getDocid()] <=> [$a->getPublicationDate() !== null, $a->getPublicationDate(), $a->getDocid()]);

        // a list: the serialized papers stay a JSON array
        return new ArrayCollection($papers);
    }

    /**
     * @return Collection<int, SectionSetting>
     */
    public function getSettings(): Collection
    {
        return $this->settings;
    }

    public function addSetting(SectionSetting $setting): self
    {
        if (!$this->settings->contains($setting)) {
            $this->settings->add($setting);
            $setting->setSection($this);
        }

        return $this;
    }

    public function removeSetting(SectionSetting $setting): self
    {
        // set the owning side to null (unless already changed)
        if ($this->settings->removeElement($setting) && $setting->getSection() === $this) {
            $setting->setSection(null);
        }

        return $this;
    }

    public function getSid(): int
    {
        return $this->sid;
    }

    public function setSid(int $sid): self
    {
        $this->sid = $sid;
        return $this;
    }


    public function getIdentifier(): ?int
    {
        return $this->getSid();
    }
}
