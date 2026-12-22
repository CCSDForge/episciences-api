<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Paper;
use App\Entity\PaperConflicts;
use App\Entity\Review;
use App\Entity\ReviewSetting;
use App\Entity\User;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Exception\InvalidQueryParameter;
use App\Repository\PapersRepository;
use App\Resource\Statistic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Visibility of the journal dashboard, as on the statistics page of Episciences (setting "displayStatistics").
 *
 * "withPapers" of the statistics (/api/statistics/ and the journal dashboard): the papers counted by each figure,
 * for the administrators and the editorial secretaries of the journal. The papers for which such a user has declared
 * a conflict of interest are not listed (only counted); the EPI administrators of the journal are not subject to the
 * conflicts. ROLE_EPIADMIN is a role of the journal of the token, as in Episciences (Episciences_Auth::isRoot()).
 */
final readonly class StatisticPapers
{
    public function __construct(private EntityManagerInterface $entityManager, private Security $security)
    {
    }

    /**
     * @throws ValidationException not a boolean
     */
    public static function isRequested(mixed $withPapers): bool
    {
        if ($withPapers === null || $withPapers === '') {
            return false;
        }

        $value = is_scalar($withPapers) ? filter_var($withPapers, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;

        if ($value === null) {
            throw InvalidQueryParameter::exception(Statistic::WITH_PAPERS_PARAM, 'A boolean is expected.', $withPapers);
        }

        return $value;
    }

    /**
     * The dashboard follows the setting "displayStatistics" of the journal: hidden by default (to everyone),
     * public, or reserved for the editorial secretaries of the journal (and the roles above).
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessDashboardIsVisible(Review $journal): void
    {
        $visibility = $journal->getSetting(ReviewSetting::DISPLAY_STATISTICS);

        // same test as Episciences: an empty value hides the statistics, any other value than "2" displays them
        if (in_array($visibility, [null, '', '0'], true)) {
            throw new AccessDeniedException('The statistics of this journal are not available');
        }

        if ($visibility !== ReviewSetting::DISPLAY_STATISTICS_SECRETARIES) {
            return;
        }

        $user = $this->security->getUser();

        // the journal of the JWT (roles of this journal, ROLE_EPIADMIN included, as in Episciences) must be the requested one
        if (!$user instanceof User || !$this->security->isGranted('ROLE_SECRETARY') || $user->getCurrentJournalID() !== $journal->getRvid()) {
            throw new AccessDeniedException('The statistics of this journal are reserved for its editorial secretaries');
        }
    }

    /**
     * @return array<int, true> the papers (PAPERID) not to list because of a declared conflict of interest
     * @throws AccessDeniedException not an administrator or an editorial secretary of the journal
     */
    public function getConflictedPapers(Review $journal): array
    {
        $user = $this->security->getUser();

        // the journal of the JWT (roles of this journal, ROLE_EPIADMIN included, as in Episciences) must be the requested one;
        // ROLE_ADMINISTRATOR inherits ROLE_SECRETARY (see role_hierarchy), so ROLE_SECRETARY covers both
        if (!$user instanceof User || !$this->security->isGranted('ROLE_SECRETARY') || $user->getCurrentJournalID() !== $journal->getRvid()) {
            throw new AccessDeniedException(sprintf('The lists of papers (%s) are reserved for the administrators and the editorial secretaries of the journal', Statistic::WITH_PAPERS_PARAM));
        }

        if ($this->security->isGranted('ROLE_EPIADMIN')) {
            return [];
        }

        if (!$journal->getSetting('isCoiEnabled')) {
            return [];
        }

        $conflicted = [];

        foreach ($this->entityManager->getRepository(PaperConflicts::class)->findBy(['by' => $user->getUid(), 'answer' => PaperConflicts::AVAILABLE_ANSWER['yes']]) as $conflict) {
            $conflicted[$conflict->getPaperId()] = true;
        }

        return $conflicted;
    }

    /**
     * The papers to list: one DOCID by counted paper (its latest version), without the conflicted papers.
     *
     * A figure counted by submission gives the version each submission ends with (['paperid' => int, 'docid' => int],
     * see SubmissionFigures::papers()): it is listed as is, not as the latest version of the paper, so that a refused
     * submission is not listed as the new submission of the same paper.
     *
     * @param array<string, list<int|array{paperid: int, docid: int}>> $paperIdsByFigure PAPERIDs (or submissions) counted by each figure
     * @param array<int, true> $conflictedPapers see getConflictedPapers()
     * @return array{0: array<string, list<int>>, 1: array<string, int>} DOCIDs by figure, number of papers not listed by figure
     */
    public function toDocIds(array $paperIdsByFigure, array $conflictedPapers): array
    {
        $visibleByFigure = [];
        $hiddenByFigure = [];
        $paperIdOf = static fn(int|array $paper): int => is_array($paper) ? (int)$paper['paperid'] : $paper;

        foreach ($paperIdsByFigure as $figure => $papers) {
            $visibleByFigure[$figure] = array_values(array_filter($papers, static fn(int|array $paper): bool => !isset($conflictedPapers[$paperIdOf($paper)])));
            $hiddenByFigure[$figure] = count($papers) - count($visibleByFigure[$figure]);
        }

        // the latest version of the papers given by PAPERID only
        $paperIds = array_values(array_filter(array_merge(...array_values($visibleByFigure)), static fn(int|array $paper): bool => !is_array($paper)));

        /** @var PapersRepository $papersRepository */
        $papersRepository = $this->entityManager->getRepository(Paper::class);
        $docIds = $paperIds === [] ? [] : $papersRepository->getLatestDocIds($paperIds);

        foreach ($visibleByFigure as $figure => $papers) {
            $figureDocIds = array_map(static fn(int|array $paper): int => is_array($paper) ? (int)$paper['docid'] : ($docIds[$paper] ?? $paper), $papers);
            sort($figureDocIds);
            $visibleByFigure[$figure] = $figureDocIds;
        }

        return [$visibleByFigure, $hiddenByFigure];
    }
}
