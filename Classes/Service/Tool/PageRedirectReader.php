<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool;

use Closure;
use Exception;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\LinkHandling\TypoLinkCodecService;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The redirects of EXT:redirects that lead to a page, as one backend user may
 * see them (ADR-340).
 *
 * Read from sys_redirect and not from the reference index: TYPO3 before
 * 13.4.25 stores the redirect of a changed slug without an index entry.
 *
 * Who sees which redirect follows the redirects module: an administrator every
 * one, anybody else those for every host and for the hosts of the sites in
 * their web mounts. Core answers that for the backend user of the request; a
 * card is written for the user of the run and shown to somebody else, so the
 * user is an argument here (ADR-083). On top, a non-administrator needs the
 * right to read the table.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class PageRedirectReader
{
    use SafeCastTrait;

    private const TABLE = 'sys_redirect';

    /** The source host of a redirect that applies to every host. */
    private const EVERY_HOST = '*';

    /** The TYPO3 release from which on a web mount covers the sites below it (`WebMountSiteFinder`). */
    private const SITES_BELOW_A_MOUNT_SINCE = '14.3.13';

    /** How many pages one query asks for; SQLite limits the length of a condition. */
    private const PAGES_PER_QUERY = 100;

    public function __construct(
        private ConnectionPool $connectionPool,
        private LinkService $linkService,
        private SiteFinder $siteFinder,
        private TableReadAccessService $tableAccess,
    ) {}

    /**
     * The enabled redirects to one of the pages, in whatever language, which
     * the user may see, by uid. Empty without EXT:redirects.
     *
     * A start or stop time is not asked: an answer that changes with the clock
     * would make an approval stale (ADR-184). A target given as an address
     * (https://…, /path) names no page and is left out.
     *
     * @param list<int> $pageUids
     *
     * @return array<int, array{host: string, path: string}>
     */
    public function leadingTo(array $pageUids, BackendUserAuthentication $user): array
    {
        return $this->visibleTo($user, $pageUids, static fn (int $page): bool => in_array($page, $pageUids, true));
    }

    /**
     * The enabled redirects to one translation of a page, like
     * {@see self::leadingTo()}. TYPO3 writes them to the page in the default
     * language, with the language as a parameter of the link.
     *
     * @return array<int, array{host: string, path: string}>
     */
    public function leadingToTranslation(int $translation, int $page, int $language, BackendUserAuthentication $user): array
    {
        return $this->visibleTo(
            $user,
            [$translation, $page],
            static fn (int $target, ?int $targetLanguage): bool => $target === $translation || ($target === $page && $targetLanguage === $language),
        );
    }

    /**
     * @param list<int>                $pageUids
     * @param Closure(int, ?int): bool $matches  asked for the page and the language a target names
     *
     * @return array<int, array{host: string, path: string}>
     */
    private function visibleTo(BackendUserAuthentication $user, array $pageUids, Closure $matches): array
    {
        if ($pageUids === [] || !$this->tableAccess->canReadTable($user, self::TABLE)) {
            return [];
        }

        $redirects = [];
        foreach (array_chunk($pageUids, self::PAGES_PER_QUERY) as $some) {
            foreach ($this->candidatesFor($some) as $row) {
                if ($matches(...$this->pageAndLanguageOf(self::toStr($row['target'] ?? '')))) {
                    $redirects[self::toInt($row['uid'] ?? 0)] = [
                        'host' => self::toStr($row['source_host'] ?? ''),
                        'path' => self::toStr($row['source_path'] ?? ''),
                    ];
                }
            }
        }

        // The same order each time: the card is compared when the run resumes.
        ksort($redirects);

        if ($redirects === [] || $user->isAdmin()) {
            return $redirects;
        }

        $visible = $this->hostsOf($user);

        return array_filter($redirects, static fn (array $redirect): bool => in_array($redirect['host'], $visible, true));
    }

    /**
     * Whether the user may see redirects for each of these source hosts.
     *
     * @param list<string> $hosts
     */
    public function maySeeHosts(array $hosts, BackendUserAuthentication $user): bool
    {
        return $hosts === []
            || ($this->tableAccess->canReadTable($user, self::TABLE)
                && ($user->isAdmin() || array_diff($hosts, $this->hostsOf($user)) === []));
    }

    /**
     * The enabled redirects whose target may be one of the pages. A first
     * selection only, {@see self::pageAndLanguageOf()} reads the target. Old
     * records hold the bare uid instead of a t3:// link.
     *
     * @param list<int> $pageUids
     *
     * @return list<array<string, mixed>>
     */
    private function candidatesFor(array $pageUids): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        // TYPO3 reads a uid with leading zeros too, as somebody may type it.
        $targets = [
            $queryBuilder->expr()->like('target', $queryBuilder->createNamedParameter('t3://page?%uid=0%')),
            $queryBuilder->expr()->like('target', $queryBuilder->createNamedParameter('0%')),
        ];
        foreach ($pageUids as $pageUid) {
            $targets[] = $queryBuilder->expr()->like('target', $queryBuilder->createNamedParameter('t3://page?%uid=' . $pageUid . '%'));
            $targets[] = $queryBuilder->expr()->like('target', $queryBuilder->createNamedParameter($pageUid . '%'));
        }

        return $queryBuilder
            ->select('uid', 'source_host', 'source_path', 'target')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('disabled', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->or(...$targets),
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * The page a redirect target links to, or 0, and the language the link
     * asks for, or null.
     *
     * @return array{int, ?int}
     */
    private function pageAndLanguageOf(string $target): array
    {
        try {
            $link = $this->linkService->resolve(trim(self::toStr(GeneralUtility::makeInstance(TypoLinkCodecService::class)->decode($target)['url'] ?? '')));
        } catch (Exception) {
            return [0, null];
        }

        if (($link['type'] ?? '') !== LinkService::TYPE_PAGE) {
            return [0, null];
        }

        parse_str(self::toStr($link['parameters'] ?? ''), $parameters);
        $language = $parameters['_language'] ?? $parameters['L'] ?? null;

        return [self::toInt($link['pageuid'] ?? 0), $language === null ? null : self::toInt($language)];
    }

    /**
     * The source hosts whose redirects the redirects module shows this
     * non-administrator: those of the sites that hold one of their web mounts,
     * and where core does the same, of the sites below one.
     *
     * @return list<string>
     */
    private function hostsOf(BackendUserAuthentication $user): array
    {
        $holdingAMount = [];
        foreach ($user->getWebmounts() as $mount) {
            try {
                $holdingAMount[] = $this->siteFinder->getSiteByPageId(self::toInt($mount))->getIdentifier();
            } catch (SiteNotFoundException) {
                continue;
            }
        }

        $sitesBelow = version_compare((new Typo3Version())->getVersion(), self::SITES_BELOW_A_MOUNT_SINCE, '>=');
        $hosts      = [self::EVERY_HOST];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!in_array($site->getIdentifier(), $holdingAMount, true)
                && (!$sitesBelow || $user->isInWebMount($site->getRootPageId()) === null)
            ) {
                continue;
            }

            foreach ($site->getAvailableLanguages($user) as $language) {
                $hosts[] = $language->getBase()->getHost();
            }
        }

        return array_values(array_filter($hosts, static fn (string $host): bool => $host !== ''));
    }
}
