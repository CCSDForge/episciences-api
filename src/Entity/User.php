<?php
declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use ApiPlatform\OpenApi\Model\MediaType;
use App\AppConstants;
use App\Controller\PapersController;
use App\Repository\UserRepository;
use App\Traits\ToolsTrait;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use finfo;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use App\Controller\MeController;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\OpenApi\OpenApiFactory;
use App\OpenApi\OpenApiSchemas;

#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: 'uuid', columns: ['uuid'])]
#[ORM\UniqueConstraint(name: 'U_USERNAME', columns: ['USERNAME'])]
#[ORM\Index(columns: ['IS_VALID'], name: 'IS_VALID')]
#[ORM\Index(columns: ['API_PASSWORD'], name: 'API_PASSWORD')]
#[ORM\Index(columns: ['FIRSTNAME'], name: 'FIRSTNAME')]
#[ORM\Index(columns: ['LASTNAME'], name: 'LASTNAME')]
#[ORM\Index(columns: ['SCREEN_NAME'], name: 'SCREEN_NAME')]
#[ORM\Index(columns: ['EMAIL'], name: 'EMAIL')]
#[ORM\Index(columns: ['REGISTRATION_DATE'], name: 'REGISTRATION_DATE')]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ApiResource(
    operations: [
        new Get(
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['user']],
                summary: 'Consult a user',
                description: 'Consult a particular user by its identifier (uid). Requires the secretary role.',
                security: [
                    ['bearerAuth' => []],
                ]
            ),
            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0]]
            ],
            security: "is_granted('ROLE_SECRETARY')"
        ),
        new GetCollection(
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['user']],
                summary: 'List users',
                description: 'List the users, optionally filtered by journal (userRoles.rvid). Requires the secretary role.',
                security: [
                    ['bearerAuth' => []],
                ]
            ),
            normalizationContext: [
                'groups' => [AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0]]
            ],
            security: "is_granted('ROLE_SECRETARY')",
            parameters: [
                self::USERS_REVIEW_ID_FILTER => new QueryParameter(filter: new ExactFilter(), property: self::USERS_REVIEW_ID_FILTER),
            ],
        ),
        new Get(
            uriTemplate: '/me',
            // The html format renders Swagger UI, which is not supported by operations served by a custom controller
            formats: ['jsonld', 'json', 'xml'],
            controller: MeController::class,
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['auth']],
                summary: 'My Account',
                description: 'Information about the currently authenticated user.',
                security: [
                    ['bearerAuth' => []],
                ]

            ),
            normalizationContext: [
                'groups' => ['read:Me']
            ],
            security: "is_granted('ROLE_USER')",
            read: false

        ),

        new Get(
            uriTemplate: '/users/{uid}/is-allowed-to-edit-citations',
            // The controller always returns a JsonResponse: the other formats are rejected (406)
            formats: ['json'],
            controller: PapersController::class,
            openapi: new OpenApiOperation(
                tags: [OpenApiFactory::OAF_TAGS['user']],
                responses: [
                    Response::HTTP_OK => new OpenApiResponse(
                        description: "is allowed to edit document's citations?",
                        content: new \ArrayObject([
                            'application/json' => new MediaType(
                                schema: new \ArrayObject([
                                    'type' => 'boolean',
                                    'example' => false,
                                ])
                            ),
                        ])
                    )

                ],
                summary: "is allowed to edit document's citations",
                description: "Check if the given user is allowed to edit the document's citations",
                parameters: [
                    new Parameter(
                        name: 'documentId',
                        in: 'query',
                        description: 'Document identifier',
                        required: true,
                        allowEmptyValue: true,
                        schema: [
                            'type' => 'integer',
                        ],
                    )
                ]
            ),

            read: false, //  to bypass the automatic retrieval of the entity in your custom operation
        ),
    ],


    order: ['uid' => 'DESC'],


)]
class User implements UserInterface, PasswordAuthenticatedUserInterface, JWTUserInterface
{
    use ToolsTrait;

    public const TABLE = 'USER';
    public const ROLE_ROOT = 'epiadmin';
    public const ROLE_SECRETARY = 'secretary';
    public const ROLE_ADMINISTRATOR = 'administrator';
    public const ROLE_EDITOR_IN_CHIEF = 'chief_editor';
    public const ROLE_GUEST_EDITOR = 'guest_editor';
    public const ROLE_COPY_EDITOR = 'copyeditor';
    public const ROLE_EDITOR = 'editor';
    public const ROLE_WEB = 'editor';
    public const EPISCIENCES_UID = 666;
    public const USERS_REVIEW_ID_FILTER = 'userRoles.rvid';
    public const ROLE_WEBMASTER = 'webmaster';

    #[Groups(['read:Me',])]
    #[ApiProperty(description: 'Identifier of the current journal')]
    private ?int $currentJournalID = null;

    /**
     * @var array
     */
    #[Groups(['read:User', 'read:Me'])]
    // Boards: one list of roles per board member
    #[ApiProperty(schema: ['type' => 'array', 'items' => ['type' => ['string', 'array'], 'items' => ['type' => 'string']]], description: 'Roles of the user, one list of roles per journal')]
    private array $roles = [];

    #[ORM\Id]
    #[ORM\Column(name: "UID", type: \Doctrine\DBAL\Types\Types::INTEGER, nullable: false, options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0]
        ])]
    #[ApiProperty(identifier: true, description: 'Unique identifier of the user')]
    private int $uid;

    #[ORM\Column(type: Types::GUID)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0]
        ])]
    #[ApiProperty(description: 'Universally unique identifier of the user')]
    private ?string $uuid = null;


    #[ORM\Column(name: "LANGUEID", type: \Doctrine\DBAL\Types\Types::STRING, length: 2, nullable: false, options: ['default' => 'fr'])]
    #[Groups([
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0],
        'read:Me'
    ])]
    #[ApiProperty(description: 'Language of the user (two-letter code)')]
    private string $langueid = 'fr';
    #[ORM\Column(name: "SCREEN_NAME", type: \Doctrine\DBAL\Types\Types::STRING, length: 250, nullable: false)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['papers']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['papers']['collection']['read'][0],
            'read:Me', 'read:News', 'read:News:Collection',
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['volume']['collection']['read'][0]

        ])]
    #[ApiProperty(description: 'Screen name (display name) of the user')]
    private string $screenName;


    #[ORM\Column(name: "USERNAME", type: \Doctrine\DBAL\Types\Types::STRING, length: 100, nullable: false)]
    #[ApiProperty(security: "is_granted('ROLE_MEMBER')")]
    #[Groups(['read:Me'])]
    private ?string $username = '';


    #[ORM\Column(name: "API_PASSWORD", type: \Doctrine\DBAL\Types\Types::STRING, length: 255)]
    private ?string $password = null;


    #[ORM\Column(name: "EMAIL", type: \Doctrine\DBAL\Types\Types::STRING, length: 320, nullable: false, options: [])]
    #[Groups([
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0],
        'read:Me'
    ])]
    #[ApiProperty(description: 'Email address of the user')]
    private string $email;


    #[ORM\Column(name: "CIV", type: \Doctrine\DBAL\Types\Types::STRING, length: 255, nullable: true)]
    #[Groups([
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
        AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0],
        'read:Me'
    ])]
    #[ApiProperty(description: 'Civility title of the user')]
    private ?string $civ = null;

    #[ORM\Column(name: "LASTNAME", type: \Doctrine\DBAL\Types\Types::STRING, length: 100, nullable: false)]
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(description: 'Last name of the user')]
    private string $lastname;


    #[ORM\Column(name: "FIRSTNAME", type: \Doctrine\DBAL\Types\Types::STRING, length: 100, nullable: true)]
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(description: 'First name of the user')]
    private ?string $firstname = null;

    #[ORM\Column(name: "MIDDLENAME", type: \Doctrine\DBAL\Types\Types::STRING, length: 100, nullable: true)]
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(description: 'Middle name of the user')]
    private ?string $middlename = null;


    #[ORM\Column(
        name: "REGISTRATION_DATE", type: \Doctrine\DBAL\Types\Types::DATETIME_MUTABLE, nullable: true, options: ['comment' => 'Date de création du compte']
    )]
    #[ApiProperty(security: "is_granted('ROLE_EPIADMIN')", description: 'Date the user account was created')]
    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    private ?\DateTimeInterface $registrationDate = null;


    #[ORM\Column(name: "MODIFICATION_DATE", type: \Doctrine\DBAL\Types\Types::DATETIME_MUTABLE, nullable: true, options: [
        'default' => new \Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp(), 'comment' => 'Date de modification du compte'])
    ]
    #[ApiProperty(security: "is_granted('ROLE_EPIADMIN')", description: 'Date the user account was last modified')]
    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    private ?\DateTimeInterface $modificationDate = null;


    #[ORM\Column(name: "ORCID", type: \Doctrine\DBAL\Types\Types::STRING, length: 19, nullable: true)]
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(description: 'ORCID identifier of the user')]
    private ?string $orcid = null;

    #[ORM\Column(name: 'ADDITIONAL_PROFILE_INFORMATION', type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(schema: [
        'type' => ['object', 'array', 'null'],
        'maxItems' => 0,
        'properties' => [
            'affiliations' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string'],
                        'rorId' => ['type' => 'string', 'format' => 'uri'],
                    ],
                ],
            ],
            'webSites' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'format' => 'uri'],
            ],
        ],
        'example' => [
            'affiliations' => [['label' => 'Centre pour la Communication Scientifique Directe', 'rorId' => 'https://ror.org/00680hx61']],
            'webSites' => ['https://www.episciences.org'],
        ],
    ])]
    #[ApiProperty(description: 'Additional profile information (affiliations and web sites) of the user')]
    private ?array $additionalProfileInformation = null;

    #[ORM\Column(name: "IS_VALID", type: \Doctrine\DBAL\Types\Types::BOOLEAN, nullable: false)]
    #[ApiProperty(security: "is_granted('ROLE_EPIADMIN')", description: 'Whether the user account is validated')]
    #[Groups(['read:User', 'read:Me'])]
    private bool $isValid = true;


    #[ORM\OneToMany(mappedBy: "user", targetEntity: UserRoles::class, orphanRemoval: true)]
    #[Groups(
        [
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['item']['read'][0],
            AppConstants::APP_CONST['normalizationContext']['groups']['user']['collection']['read'][0],
            'read:Me',
        ])]
    #[ApiProperty(description: 'Roles of the user in the journal of the token (all the journals for the connected user)')]
    private Collection $userRoles;


    /**
     * IRIs of the papers the user submitted at least one version of, one by paper (its latest version), in the
     * journal of the token (every journal without journal), set by SetUserPapersSubscriber from their identifiers
     * only: not a Doctrine relation, which loaded every paper of the user (DOCUMENT included) to render IRIs,
     * and multiplied the rows of GET /users/{uid} once fetch-joined with the roles.
     *
     * @var list<string>
     */
    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(
        description: 'IRIs of the papers the user submitted a version of, in the journal of the token: one by paper, its latest version',
        jsonldContext: ['@type' => '@id'],
        schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'iri-reference', 'example' => '/api/papers/1']]
    )]
    private array $papers = [];

    #[Groups(['read:User', 'read:Me'])]
    #[ApiProperty(description: 'Picture of the user (data URI)')]
    private ?string $picture = null;

    /**
     * @var Collection<int, News>
     */
    #[ORM\OneToMany(mappedBy: 'creator', targetEntity: News::class)]
    #[Groups(['read:User', 'read:Me'])]
    // Rendered as IRIs only: not fetch-joined by the eager loading of API Platform (force_eager), which
    // multiplied the rows of GET /users/{uid} (roles x news)
    #[ApiProperty(fetchEager: false)]
    private Collection $news;
    #[Groups(['read:Boards'])]
    #[ApiProperty(schema: [
        'type' => ['array', 'null'],
        'items' => [
            'type' => 'object',
            'properties' => [
                'sid' => ['type' => 'integer'],
                'titles' => OpenApiSchemas::NULLABLE_TRANSLATED_TEXT,
            ],
        ],
    ])]
    private ?array $assignedSections = null;

    public function __construct(array $options = [])
    {
        $this->userRoles = new ArrayCollection();
        $this->news = new ArrayCollection();

        $this->setOptions($options);


    }

    public function getUid(): ?int
    {
        return $this->uid;
    }

    public function getLangueid(): ?string
    {
        return $this->langueid;
    }

    public function setLangueid(string $langueid): self
    {
        $this->langueid = $langueid;

        return $this;
    }

    public function getScreenName(): ?string
    {
        return $this->screenName;
    }

    public function setScreenName(string $screenName): self
    {
        $this->screenName = $screenName;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username = null): self
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;

        return $this;
    }

    /**
     * @return string
     */
    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @param string $email
     * @return User
     */
    public function setEmail(string $email): User
    {
        $this->email = $email;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getCiv(): ?string
    {
        return $this->civ;
    }

    /**
     * @param string|null $civ
     * @return User
     */
    public function setCiv(?string $civ): User
    {
        $this->civ = $civ;
        return $this;
    }

    /**
     * @return string
     */
    public function getLastname(): string
    {
        return $this->lastname;
    }

    /**
     * @param string $lastname
     * @return User
     */
    public function setLastname(string $lastname): User
    {
        $this->lastname = $lastname;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getFirstname(): ?string
    {
        return $this->firstname;
    }

    /**
     * @param string|null $firstname
     * @return User
     */
    public function setFirstname(?string $firstname): User
    {
        $this->firstname = $firstname;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getMiddlename(): ?string
    {
        return $this->middlename;
    }

    /**
     * @param string|null $middlename
     * @return User
     */
    public function setMiddlename(?string $middlename): User
    {
        $this->middlename = $middlename;
        return $this;
    }

    /**
     * @return DateTime|null
     */
    public function getRegistrationDate(): ?DateTime
    {
        return $this->registrationDate;
    }

    /**
     * @param DateTime|null $registrationDate
     * @return User
     */
    public function setRegistrationDate(?DateTime $registrationDate): User
    {
        $this->registrationDate = $registrationDate;
        return $this;
    }

    /**
     * @return DateTime|null
     */
    public function getModificationDate(): ?DateTime
    {
        return $this->modificationDate;
    }

    /**
     * @param DateTime|null $modificationDate
     * @return User
     */
    public function setModificationDate(?DateTime $modificationDate): User
    {
        $this->modificationDate = $modificationDate;
        return $this;
    }

    /**
     * @return bool
     */
    #[ApiProperty(security: "is_granted('ROLE_EPIADMIN')")]
    #[Groups(['read:User', 'read:Me'])]
    public function getIsValid(): bool
    {
        return $this->isValid;
    }

    /**
     * @param bool $isValid
     * @return User
     */
    public function setIsValid(bool $isValid): User
    {
        $this->isValid = $isValid;
        return $this;
    }


    /**
     * @return \Doctrine\Common\Collections\Collection<int, \App\Entity\UserRoles>
     */
    public function getUserRoles(): Collection
    {
        return $this->userRoles;
    }

    public function getSalt(): ?string
    {
        return null;
    }

    #[\Deprecated('Empty since credentials are never cleared, as the plain password is never stored.')]
    public function eraseCredentials(): void
    {
        // No-op: the plaintext password is never kept on the entity.
    }

    public function addUserRoles(UserRoles $userRole): self
    {
        if (!$this->userRoles->contains($userRole)) {
            $this->userRoles[] = $userRole;
            $userRole->setUser($this);
        }

        return $this;
    }

    public function removeRole(UserRoles $userRole): self
    {
        // set the owning side to null (unless already changed)
        if ($this->userRoles->removeElement($userRole) && $userRole->getUser() === $this) {
            $userRole->setUser(null);
        }

        return $this;
    }


    /**
     * @return list<string>
     */
    public function getPapers(): array
    {
        return $this->papers;
    }

    /**
     * @param list<string> $papers IRIs of the papers
     */
    public function setPapers(array $papers): self
    {
        $this->papers = $papers;
        return $this;
    }


    /**
     * @param $roleId
     * @param int $rvId
     * @return bool
     */
    public function hasRole($roleId, int $rvId): bool
    {
        return in_array('ROLE_' . strtoupper((string) $roleId), $this->getRoles($rvId), true);
    }

    /**
     * @param int|null $rvId
     * @return array
     */
    public function getRoles(?int $rvId = null): array
    {
        if ($this->roles === []) {
            return $this->rolesProcessing($rvId);
        }

        return $this->roles;
    }

    private function rolesProcessing(?int $rvId = null): array
    {
        $roles = [];
        $prefix = 'ROLE_';

        $elements = $this->userRoles->toArray();

        /* @var UserRoles $userRole */
        foreach ($elements as $userRole) {

            $currentRole = $prefix . strtoupper((string) $userRole->getRoleid());
            $roles[$userRole->getRvid()][] = $currentRole;
        }
        return ($rvId === null || !array_key_exists($rvId, $roles)) ? ['ROLE_USER'] : $roles[$rvId];
    }

    public function setRoles(array $roles = []): self
    {
        $this->roles = $roles;
        return $this;

    }

    /**
     * @param int $uid
     * @return User
     */
    public function setUid(int $uid): User
    {
        $this->uid = $uid;
        return $this;
    }

    public function processPicturePath(?string $pictureDir = null, string $encoderType = AppConstants::BASE_64, string $prefix = '', string $format = 'jpg'): self
    {

        if ($pictureDir && $this->getUuid()) {
            $cleanedUuid = str_replace('-', '', $this->getUuid());
            $wrap = wordwrap($cleanedUuid, 2, DIRECTORY_SEPARATOR, true);
            $picturePath = sprintf('%s%s/%s%s.%s', $pictureDir, $wrap, $prefix, $cleanedUuid, $format);
            if ($this->hasPicture($picturePath)) {
                if ($encoderType !== '' && $encoderType !== '0') {
                    $imageData = null;
                    $image = file_get_contents($picturePath);
                    if ($image) {
                        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                        $mimeType = $fileInfo->buffer($image);
                        if ($encoderType === AppConstants::BASE_64) {
                            $imageData = base64_encode($image);
                        }

                        if ($imageData) {
                            $this->picture = sprintf('data:%s;%s,%s', $mimeType, $encoderType, $imageData);
                        }
                    }
                } else {
                    $this->picture = sprintf('/user/picture/%s/%s%s.%s', $wrap, $cleanedUuid, $prefix, $format);
                }
            }
        }
        return $this;
    }

    public static function createFromPayload($username, array $payload): User
    {
        $user = new User();
        $user->setUid($payload['uid'] ?? null);
        $user->setUsername($payload['username'] ?? null);
        $user->setRoles($payload['roles'] ?? []);
        $user->setCurrentJournalID($payload['rvId']);
        return $user;
    }

    public function getUserIdentifier(): string
    {
        return $this->getUsername();
    }

    public function setCurrentJournalID(?int $currentJournalID): self
    {
        $this->currentJournalID = $currentJournalID;
        return $this;
    }

    public function getCurrentJournalID(): ?int
    {
        return $this->currentJournalID;
    }

    public function getAdditionalProfileInformation(): ?array
    {
        return $this->additionalProfileInformation;
    }

    public function setAdditionalProfileInformation(?array $additionalProfileInformation = null): self
    {
        $this->additionalProfileInformation = $additionalProfileInformation;
        return $this;
    }

    public function getOrcid(): ?string
    {
        return $this->orcid;
    }

    public function setOrcid(?string $orcid = null): self
    {
        $this->orcid = $orcid;
        return $this;
    }

    public function getPicture(): ?string
    {
        return $this->picture;
    }

    /**
     * @return Collection<int, News>
     */
    public function getNews(): Collection
    {
        return $this->news;
    }

    public function addNews(News $news): static
    {
        if (!$this->news->contains($news)) {
            $this->news->add($news);
            $news->setCreator($this);
        }

        return $this;
    }

    public function removeNews(News $news): static
    {
        // set the owning side to null (unless already changed)
        if ($this->news->removeElement($news) && $news->getCreator() === $this) {
            $news->setCreator(null);
        }

        return $this;
    }

    public function getAssignedSections(): ?array
    {
        return $this->assignedSections;
    }

    public function setAssignedSections(?array $assignedSections = null): void
    {
        $this->assignedSections = $assignedSections;
    }

    public function getUuid(): ?string
    {
        return $this->uuid;
    }

    public function setUuid(string $uuid): static
    {
        $this->uuid = $uuid;
        return $this;
    }

    public function setOptions(array $options): void
    {
        $classMethods = get_class_methods($this);
        foreach ($options as $key => $value) {
            $key = self::convertToCamelCase($key, '_', true);
            $method = 'set' . $key;
            if (in_array($method, $classMethods, true)) {
                $this->$method($value);
            }
        }
    }


    public function hasPicture(string $picturePath): bool
    {
        return is_readable($picturePath);
    }
}
