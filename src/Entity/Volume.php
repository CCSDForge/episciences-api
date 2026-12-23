<?php

namespace App\Entity;

use App\OpenApi\OpenApiSchemas;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use App\AppConstants;
use App\OpenApi\OpenApiFactory;
use App\OpenApi\QueryParameters;
use App\Repository\VolumeRepository;
use App\State\VolumeStateProvider;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints\Choice;


#[ORM\Table(name: self::TABLE)]
#[ORM\Index(columns: ['RVID'], name: 'FK_CONFID_idx')]
#[ORM\Entity(repositoryClass: VolumeRepository::class)]
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/volumes/{vid}',
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['sections_volumes']],
                summary: 'Consult a particular volume',
                description: 'Retrieve a single volume (with its titles, metadata and sorted papers) by replacing {vid} with the volume identifier. A volume without published paper returns a 404, unless its journal displays the empty volumes (its `papers` is then empty), as in the list; with a token, the users who manage it (editorial secretaries of its journal and roles above, editors assigned to it) still open it. ' . self::TOKEN_ACCESS_DESCRIPTION,
                parameters: [
                    new Parameter(name: 'rvcode', in: 'query', description: QueryParameters::JOURNAL_CODE_DESCRIPTION, schema: QueryParameters::STRING), // the volume must belong to this journal
                    new Parameter(name: self::PAPERS_PARAM, in: 'query', description: self::PAPERS_PARAM_DESCRIPTION, schema: QueryParameters::BOOLEAN),
                ],

            ),

            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0]],
            ],
            parameters: [
                self::PAPERS_PARAM => new QueryParameter(schema: QueryParameters::BOOLEAN, constraints: [new Choice(choices: QueryParameters::BOOLEAN_VALUES)]),
            ],


        ),
        new GetCollection(
            uriTemplate: self::DEFAULT_URI_TEMPLATE,
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['sections_volumes']],
                summary: 'Volumes list',
                description: 'Retrieve the list of volumes of the journals (titles, year, number, type...), ordered by position. Can be filtered by journal code, year(s) and volume type(s). ' . self::TOKEN_ACCESS_DESCRIPTION,

                parameters: [
                    new Parameter(name: 'rvcode', in: 'query', description: QueryParameters::JOURNAL_CODE_DESCRIPTION, schema: QueryParameters::STRING),
                    new Parameter(name: 'year[]', in: 'query', description: 'Year(s) of the volume', schema: QueryParameters::INTEGERS),
                    new Parameter(name: 'type[]', in: 'query', description: 'Volume type(s): special_issue, proceedings', schema: QueryParameters::STRINGS),
                    new Parameter(name: self::PAPERS_PARAM, in: 'query', description: self::PAPERS_PARAM_DESCRIPTION, schema: QueryParameters::BOOLEAN),
                ],

            ),
            order: ['position' => AppConstants::ORDER_ASC, 'rvid' => AppConstants::ORDER_DESC, 'vid' => AppConstants::ORDER_DESC],
            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]],
            ],
            parameters: [
                // Filter of the collection only (declared on the resource, it would also filter the items)
                'vid' => new QueryParameter(filter: new ExactFilter(), property: 'vid'),
                self::PAPERS_PARAM => new QueryParameter(schema: QueryParameters::BOOLEAN, constraints: [new Choice(choices: QueryParameters::BOOLEAN_VALUES)]),
            ],
        ),
    ],
    provider: VolumeStateProvider::class,
)]
class Volume extends AbstractVolumeSection implements EntityIdentifierInterface
{
    public const TABLE = 'VOLUME';
    public const DEFAULT_URI_TEMPLATE = '/volumes{._format}';

    #[ORM\Column(name: 'VID', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Identifier of the volume')]
    private int $vid;

    /**
     * @param int $vid
     * @return Volume
     */
    public function setVid(int $vid): self
    {
        $this->vid = $vid;
        return $this;
    }


    #[ORM\Column(name: 'RVID', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]

    #[ApiProperty(description: 'Identifier of the journal (review) the volume belongs to')]
    private int $rvid;

    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ORM\Column(name: 'vol_year', type: \Doctrine\DBAL\Types\Types::STRING, length: 9, nullable: true)]
    #[ApiProperty(description: 'Year of the volume (e.g. "2023")')]
    private ?string $vol_year = null;

    #[ORM\Column(name: 'vol_num', type:\Doctrine\DBAL\Types\Types::STRING, length: 6, nullable: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Number of the volume (e.g. "1")')]
    private ?string $vol_num = null;

    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]

    #[ApiProperty(
        description: 'Type of the volume (special issue or conference proceedings)',
        schema: [
            'type' => ['array', 'null'],
            'items' => ['type' => 'string', 'enum' => ['special_issue', 'proceedings']],
            'example' => ['special_issue'],
        ]
    )]
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::SIMPLE_ARRAY, nullable: true)]
    private ?array $vol_type = null;

    #[ORM\Column(name: 'POSITION', type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]
    )]
    #[ApiProperty(description: 'Position of the volume in the journal (ordering)')]
    private int $position;


    #[ORM\Column(name: 'BIB_REFERENCE', type: \Doctrine\DBAL\Types\Types::STRING, length: 255, nullable: true, options: ['comment' => "Volume's bibliographical reference"])]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Bibliographical reference of the volume')]
    private string $bibReference;


    #[ORM\Column(name: 'titles', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Titles of the volume translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $titles = null;
    #[ORM\Column(name: 'descriptions', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ApiProperty(description: 'Descriptions of the volume translated by language code', schema: OpenApiSchemas::NULLABLE_TRANSLATED_TEXT)]
    private ?array $descriptions = null;

    #[ORM\OneToMany(mappedBy: 'volume', targetEntity: Paper::class)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0],

        ]

    )]
    #[ApiProperty(
        schema: [
            'description' => 'Papers of the volume, sorted by position (the papers without position last), then by paper',
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'paperid' => ['type' => 'integer'],
                    'status' => ['type' => 'integer', 'description' => 'Workflow status of the paper (see the STATUS_* constants)'],
                    'paperPosition' => ['type' => ['integer', 'null']],
                ],
            ],
        ]
    )]
    private Collection $papers;

    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            #AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0],

        ]

    )]
    #[ORM\OneToMany(mappedBy: 'volume', targetEntity: VolumeSetting::class)]

    #[ApiProperty(security: Review::SETTINGS_SECURITY)]
    private Collection $settings;

    #[ORM\OneToMany(mappedBy: 'volume', targetEntity: VolumeProceeding::class)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            #AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0],

        ]

    )]
    private Collection $settings_proceeding;

    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]
        ]

    )]
    #[ORM\OneToMany(mappedBy: 'volume', targetEntity: VolumeMetadata::class, orphanRemoval: true)]
    private Collection $metadata;

    public function __construct(array $options = [])
    {
        parent::__construct($options);

        $this->papers = new ArrayCollection();
        $this->settings = new ArrayCollection();
        $this->settings_proceeding = new ArrayCollection();
        $this->metadata = new ArrayCollection();
    }

    /**
     * @param Collection $papers
     * @return Volume
     */
    public function setPapers(Collection $papers): self
    {
        $this->papers = $papers;
        return $this;
    }

    public function getVid(): ?int
    {
        return $this->vid;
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

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getBibReference(): ?string
    {
        return $this->bibReference;
    }

    public function setBibReference(?string $bibReference): self
    {
        $this->bibReference = $bibReference;

        return $this;
    }

    /**
     * @return array|null
     */
    public function getDescriptions(): ?array
    {
        return $this->descriptions;
    }

    /**
     * @param array $descriptions
     * @return Volume
     */
    public function setDescriptions(array $descriptions): self
    {
        $this->descriptions = $descriptions;
        return $this;
    }

    /**
     * @return array|null
     */
    public function getTitles(): ?array
    {
        return $this->titles ?? ['en' => 'volume_' . $this->getVid() . '_title'];
    }

    /**
     * @param array $titles
     * @return Volume
     */
    public function setTitles(array $titles): self
    {
        $this->titles = $titles;
        return $this;
    }

    /**
     * @param bool $forceSort
     * default false : to avoid sorting again each time the function.
     * Can be invoked for the first time in "VolumeSubscriber::processVolumePapersCollection" function with the parameter set to true.
     * Sorting is already performed by the query, so it is no longer necessary
     * @return Collection
     */

    public function getPapers(bool $forceSort = false): Collection
    {

        if (!$forceSort) {
            return $this->papers;
        }

        return new ArrayCollection(self::sortPapers($this->papers->toArray()));
    }

    /**
     * The papers in the order of the volume: by position (the papers without position last), then by paper.
     *
     * @param Paper[] $papers
     * @return list<Paper>
     */
    public static function sortPapers(array $papers): array
    {
        usort($papers, static function(Paper $a, Paper $b): int {
            $posA = $a->getPaperPosition() ?? PHP_INT_MAX;
            $posB = $b->getPaperPosition() ?? PHP_INT_MAX;

            if ($posA === $posB) {
                return $a->getPaperid() <=> $b->getPaperid();
            }

            return $posA <=> $posB;
        });

        return $papers;
    }

    public function addPaper(Paper $paper): self
    {
        if (!$this->papers->contains($paper)) {
            $this->papers->add($paper);
            $paper->setVolume($this);
        }

        return $this;
    }

    public function removePaper(Paper $paper): self
    {
        // set the owning side to null (unless already changed)
        if ($this->papers->removeElement($paper) && $paper->getVolume() === $this) {
            $paper->setVolume(null);
        }

        return $this;
    }

    /**
     * @return Collection<int, VolumeSetting>
     */
    public function getSettings(): Collection
    {
        return $this->settings;
    }

    /**
     * @return \Doctrine\Common\Collections\Collection<int, \App\Entity\VolumeProceeding>
     */
    public function getSettingsProceeding(): Collection
    {
        return $this->settings_proceeding;
    }

    public function addSetting(VolumeSetting $setting): self
    {
        if (!$this->settings->contains($setting)) {
            $this->settings->add($setting);
            $setting->setVolume($this);
        }

        return $this;
    }


    public function addSettingProceeding(VolumeProceeding $setting): self
    {
        if (!$this->settings_proceeding->contains($setting)) {
            $this->settings_proceeding->add($setting);
            $setting->setVolume($this);
        }

        return $this;
    }

    public function removeSetting(VolumeSetting $setting): self
    {
        // set the owning side to null (unless already changed)
        if ($this->settings->removeElement($setting) && $setting->getVolume() === $this) {
            $setting->setVolume(null);
        }

        return $this;
    }

    public function removeSettingProceeding(VolumeProceeding $setting): self
    {
        // set the owning side to null (unless already changed)
        if ($this->settings_proceeding->removeElement($setting) && $setting->getVolume() === $this) {
            $setting->setVolume(null);
        }

        return $this;
    }

    /**
     * @return Collection<int, VolumeMetadata>
     */
    public function getMetadata(): Collection
    {
        return $this->metadata;
    }

    public function addMetadata(VolumeMetadata $metadata): self
    {
        if (!$this->metadata->contains($metadata)) {
            $this->metadata->add($metadata);
            $metadata->setVolume($this);
        }

        return $this;
    }

    public function removeMetadata(VolumeMetadata $metadata): self
    {
        // set the owning side to null (unless already changed)
        if ($this->metadata->removeElement($metadata) && $metadata->getVolume() === $this) {
            $metadata->setVolume(null);
        }

        return $this;
    }

    public function getVolYear(): ?string
    {
        return $this->vol_year;
    }

    public function setVolYear(?string $vol_year): static
    {
        $this->vol_year = $vol_year;

        return $this;
    }

    public function getVolType(): ?array
    {
        return $this->vol_type;
    }

    public function setVolType(?array $vol_type): static
    {
        $this->vol_type = $vol_type;

        return $this;
    }


    public function getVolNum(): ?string
    {
        return $this->vol_num;
    }

    public function setVolNum(?string $vol_num): self
    {
        $this->vol_num = $vol_num;
        return $this;
    }

    public function getIdentifier(): ?int
    {
        return $this->getVid();
    }
}
