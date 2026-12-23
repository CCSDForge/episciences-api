<?php

namespace App\Entity;

use App\Traits\ToolsTrait;
use Doctrine\Common\Collections\Collection;

abstract class AbstractVolumeSection
{

    use ToolsTrait;

    /**
     * `papers=false`: the papers of the volumes (sections) are not serialized (VolumeSectionPapersContextBuilder),
     * their number stays in totalPublishedArticles. Serialized by default.
     */
    public const PAPERS_PARAM = 'papers';
    /** Appended to the descriptions of the operations: what a token changes */
    public const TOKEN_ACCESS_DESCRIPTION = 'With a token, the EPI administrators, the chief editors, the administrators and the editorial secretaries of the journal of the token get its volumes and sections with all their papers (`status` of each paper, the unpublished ones included) and their `settings` (returned by the item endpoint only for a volume, by both endpoints for a section); its editors get those they are assigned to as editor with all their papers. The other users and the other journals get the response of a request without token, which is the public view.';
    public const PAPERS_PARAM_DESCRIPTION = 'If false, the papers (`papers`) are not returned, which makes the response much lighter; their number stays in `totalPublishedArticles`. Returned by default.';

    protected array $committee;
    protected ?int $totalPublishedArticles = null;

    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * @return array
     */
    public function getCommittee(): array
    {
        return $this->committee;
    }

    /**
     * @param array $committee
     * @return AbstractVolumeSection
     */
    public function setCommittee(array $committee): self
    {
        $this->committee = $committee;
        return $this;
    }

    /**
     * @return int|null null until computed or set
     */
    public function getTotalPublishedArticles(): ?int
    {
        return $this->totalPublishedArticles;
    }

    abstract public function getPapers(): Collection;

    /**
     * Without a value, counts the published papers of the collection (which must then be loaded).
     *
     * @return AbstractVolumeSection
     */
    public function setTotalPublishedArticles(?int $totalPublishedArticles = null): self
    {
        if ($totalPublishedArticles === null) {
            $totalPublishedArticles = 0;

            foreach ($this->getPapers() as $paper) {
                if ($paper->isPublished()) {
                    ++$totalPublishedArticles;
                }
            }
        }

        $this->totalPublishedArticles = $totalPublishedArticles;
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

}
