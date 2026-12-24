# Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

<!--
## Unreleased
### Fixed
### Added
### Changed
### Deprecated
### Removed
### Security
-->
# Unreleased

### Added
- `GET /api/volumes/{vid}`, `GET /api/volumes`, `GET /api/sections/{sid}` and `GET /api/sections`: `papers=false` leaves out the papers of the volumes and sections (`papers`), which makes the response much lighter (e.g. a page of 30 sections from 36 KB to 8 KB, of 30 volumes from 54 KB to 27 KB). Their number stays in `totalPublishedArticles` (JSON-LD), and the volumes and sections listed are unchanged. Without the parameter, the response is unchanged; a value other than a boolean returns a 422 (#158).
- `GET /api/papers/?full=true`: each paper also holds `document` (title, abstract, authors...), as `GET /api/papers/{docid}`, so that a list no longer needs one request per paper. At most 30 papers per page, the default page size: `itemsPerPage` above 30 or `pagination=false` return a 400. The properties restricted to the managers of the paper stay restricted (#157).
- `GET /api/papers/` (JSON-LD): `hydra:range.counts` gives the number of papers of each publication year and type of the facets (0 for a value without paper). The count of each facet follows the filter of the other one, as the list of papers: the years are counted among the requested `type[]`, the types in the requested `year[]` (except with `only_accepted`, whose list ignores the years). The lists `publicationYears` and `types` are unchanged (#156).
- OpenAPI: `hydra:range` of `GET /api/papers/` is documented (publication years, types and their counts, computed on the public papers whoever the user) (#156).
- `GET /api/volumes`, `GET /api/sections` and their items: each paper of `papers` holds its `status`, which tells the unpublished papers listed with a token to the managers of the journal. OpenAPI documents what a token changes in these responses, and that a request without token returns the public view. `totalPublishedArticles` is documented as the number of published papers, whatever the papers listed.

### Fixed
- `GET /api/journals/{code}`: the settings already public in Episciences are returned again to every reader in `settings`, so that the front-ends display the ISSN and the notice of the journal again (also in the metadata of the papers): the ISSN (`ISSN`, `ISSN_PRINT`), the contacts (`contactJournal`, `contactJournalEmail`, `contactJournalNotice`, `contactTechSupportEmail`), `journalAssignedDoi`, `journalCreationYear`, `journalDescription`, `journalKeywords`, `journalPublisher` and `journalPublisherLoc`. The other settings stay for the managers of the journal; the list of journals still returns none.
- `GET /api/papers/{docid}`: when the requested version of a paper cannot be read by the user (e.g. an obsolete version), its published version is returned, as Episciences redirects to it, with or without a token and from any version of the paper. It was only found from the paperid, without token. A paper without published version returns its latest accepted version, so that the papers listed with `only_accepted` are still found from their paperid; a paper with neither returns a 404.
- Paginated collections (`GET /api/papers/` and the other Doctrine collections) now have a stable order: the identifier of the item ends the sort (e.g. the papers sharing the same publication date are sorted by `docid`, in the direction of the sort). Walking the pages could return some items twice and never return others (#155).
- Collections: the `X-Total-Count` response header gives the total number of items, whatever the format (a plain JSON collection holds no metadata), so that a client can tell that it received only part of the collection: a page, a capped collection requested without pagination (`pagination=false`, at most 1000 items, also flagged by `X-Truncated-Max-Items`), or an `itemsPerPage` above the maximum, lowered to 1000. Without pagination, the total is only counted when the collection is truncated, and the header is absent when it is unknown. Exposed through CORS and documented in OpenAPI, with the maximum of `itemsPerPage` (#204).
- Collections requested without pagination and truncated: `hydra:totalItems` (JSON-LD) now gives the total number of items, as `X-Total-Count`, instead of the number of items returned (at most 1000), still without pagination links. `GET /api/browse/authors/?pagination=false` now gets the total number of authors from Solr, so these headers and `hydra:totalItems` are also correct there; with a `search` filter, Solr gives no total: a truncated list is flagged without it (#204).
- `GET /api/journals/boards/{code}`: `itemsPerPage` above the maximum is lowered to 1000, as documented (#204).
- `GET /api/papers/`: the facets (`hydra:range`: publication years and types) are computed on the requested section (`sid`) and volume (`vid`, one or several), and on the journal given by `rvid` without `rvcode` (they were computed on all the journals); also when no paper matches the other filters. The requested `year[]` and `type[]` are still ignored, so that choosing a value does not hide the other ones. An empty `type[]` value is now ignored by the list of papers, as by the counts, instead of returning no paper (#156).
- Plain JSON format (`Accept: application/json`): the volumes and sections now hold `committee` and `totalPublishedArticles`, and the items get the same additions as in JSON-LD (the item normalizer of the application also handles this format) (#158).
- `GET /api/papers/{docid}` (JSON-LD): a paper without conflict of interest returns an empty list of `conflicts`, as in JSON, instead of a collection; the conflicts of a paper, when returned, are keyed by answer then by uid, as documented.
- OpenAPI: the volumes and sections document `committee` and `totalPublishedArticles` in every format, not only in JSON-LD; the papers of `GET /api/papers/` document the properties returned with `full=true` (`document` and, according to the role, the confidential ones); `editors`, `copyEditors`, `coAuthors` and `conflicts` of the papers are documented as returned (objects keyed by uid, by answer for the conflicts); a period separates a description from its confidentiality note; the properties whose schema is declared by hand (e.g. the translated titles and descriptions) keep their description; the settings of the sections have their own schema; `rvcode` of `GET /api/sections` is documented as on the other collections; in JSON-LD, the objects returned without `@id` (statistics, outputs of the stats, browse, search and boards) no longer document it as required; the `value` of each statistic of `GET /api/journals/stats/*` is documented with its own schema (e.g. the delays and the dashboard; a number of submissions or users, their breakdown being in `details`); the `document` of the papers (item, and list with `full=true`) describes its first levels (`database`, `journal`).
- `GET /api/papers`, `GET /api/papers/{docid}` and papers voter: as on Episciences, an editor (copy editor) reads every paper of their journal unless it restricts them to their assigned papers: an empty `encapsulateEditors` (`encapsulateCopyEditors`) setting, or a setting never saved, no longer restricts them; only a value other than "0" does.
- `GET /api/sections` with a token: the requested journal (`rvcode`) is applied, as in offline mode; it was ignored.
- Volumes and sections read with a token (`GET /api/volumes`, `GET /api/sections` and their items, `hydra:range` of the volumes): tighten the access checks, as in Episciences. The secretaries (and the administrators, the chief editors) read every volume and section of their journal with all its papers; the editors, those they are assigned to as editor; the others, and the other journals, are read as in offline mode. The `settings` of the volumes and sections are only returned to the secretaries (and the roles above) of their journal.
- `GET /api/volumes` without `rvcode` (JSON-LD): the facets (`hydra:range`: years and types) are computed on the volumes the list returns, as with `rvcode`; they were computed on every volume, so that a value could return no volume.
- Volumes read with a token by the secretaries of their journal or their assigned editors (`papers` of `GET /api/volumes` and of its items): the papers are listed in the order of the volume (position, then paper), as for the other readers and in Episciences; the unpublished papers came first.
- Sections (`papers` of `GET /api/sections` and of its items): the obsolete versions of the papers (replaced by a later version) are no longer listed, as for the volumes and in Episciences; they are read through the paper (`GET /api/papers/?paperid=`).
- Sections (`papers` of `GET /api/sections` and of its items): the papers are listed in a stable order, as in Episciences: the latest published first, then the latest version (`docid`); the unpublished papers (read with a token) last. Their order was not defined.
- `GET /api/users` and `GET /api/users/{uid}`: tighten the roles returned with the users (`userRoles`): those of the journal of the token, as in Episciences. The connected user still gets all their own roles (`GET /api/me`).
- `GET /api/volumes/{vid}`: the setting of the journal on the empty volumes (`displayEmptyVolumes`) is applied with or without `rvcode`: a volume without published paper opens when its journal displays them, and returns a 404 otherwise. Without `rvcode`, it always returned a 404.
- `GET /api/volumes/{vid}` and `GET /api/sections/{sid}` read with a token: the secretaries (and the roles above) open every volume and section of their journal, and the editors those they are assigned to, even without any paper, as they are listed. For the other readers, a section without published paper still returns a 404.
- `GET /api/sections/{sid}`: the requested journal (`rvcode`) is applied, as on `GET /api/volumes/{vid}` and in Episciences: a section of another journal returns a 404, as an unknown journal; without `rvcode`, every section still opens. It was ignored.
- `GET /api/papers/{docid}`: the requested journal (`rvcode`) is applied, as on the volumes, the sections and in Episciences: a paper of another journal (or its published version) returns a 404, as an unknown journal; without `rvcode`, every paper still opens. It was ignored.
- `GET /api/volumes` (and the years and types of `hydra:range`) read with a token: the secretaries (and the roles above) also get the volumes of their journal without any paper, and the editors the volumes they are assigned to, as the management of the volumes in Episciences.
- `GET /api/volumes`: an error while preparing the papers of a page of volumes returns an error response, as for a single volume, instead of being only logged. OpenAPI: the `settings` of a volume are documented as returned by its item only, as they are.
- `ROLE_EPIADMIN` is a role of the journal of the token, as in Episciences: the `settings`, `doiSettings`, `status`, `creation` and `piwikid` of the journals, and the statistics reserved for the editorial secretaries (`withPapers` included), are only returned for this journal.
- Removed PHP and Doctrine deprecations: `User::eraseCredentials()` is documented empty with `#[\Deprecated]` (the plain password is never stored), the `orderBy`/`addOrderBy` calls of the repositories (`SectionRepository`, `PaperLogRepository`, `CommitteeTrait`) pass the `SortDirection` enum instead of a string, and the arbitrary joins by entity class (`CommitteeTrait`, `VolumeRepository`, `PaperLogRepository`, `SectionRepository`) use `Join::ON` instead of the deprecated `Join::WITH`. No behavioural change.
- `GET /api/papers/` with a token: the papers deleted by their author or removed by the journal are no longer listed, whatever the role and the scope, as in the management and author lists of Episciences. The users who manage them still read them with `GET /api/papers/{docid}`. The obsolete versions stay listed (`?paperid=`).
- OpenAPI: `settings` of `GET /api/journals/{code}` is no longer described as confidential only (the public settings are returned to every reader), and `GET /api/papers/` tells which papers the editors and copy editors get.

### Changed
- Papers: the raw metadata of the repository (`RECORD` column), never returned by the API, is no longer loaded with the papers. Responses are unchanged.
- JSON-LD responses are faster on large collections: the metadata of the resources are read from the cache instead of being computed again for each item (e.g. `GET /api/papers/?pagination=false`, 1000 papers: about half the time). Responses are unchanged.
- `GET /api/users/{uid}`: the papers and news of the user, returned as IRIs, are no longer loaded in the same query as their roles, which multiplied the rows read for the users with many papers and roles. Responses are unchanged.
- `GET /api/me` and `GET /api/users/{uid}`: `papers` now lists each paper the user submitted a version of once, as its latest version, also when that version was submitted by another account (e.g. a published version submitted by the journal staff); it listed every version they submitted. Only the papers of the journal of the token are listed (those of every journal for a token without journal); it listed their papers in every journal. The list is built from the identifiers of the papers instead of loading them. The format is unchanged (IRIs of the papers).
- Journals: their settings are only loaded when they are read, instead of with every journal. The collections holding journals (e.g. the papers, each with its journal) no longer load the settings of all their journals (`GET /api/papers/?pagination=false`, 1000 papers: about 20 % faster). Responses are unchanged.
- Updated the dependencies (PHP 8.5, Symfony 7.4, API Platform 5.0, api-platform/test 5.0); removed the obsolete `symfony/proxy-manager-bridge`.
- Migrated to API Platform 5.0. Strict version bump, zero behaviour change. Internal note: the resource mapping now scans `src/Entity` (which declares `#[ApiResource]` on `Volume`, `Section`, `News`, `Paper`, …) in addition to `src/Resource`; `serializer.hydra_prefix` is restored to `true` (API Platform 5 defaults it to `false`) so the JSON-LD decorated collections keep their `hydra:`-prefixed keys (`hydra:totalItems`, `hydra:member`, `hydra:totalPublishedArticles`, `hydra:range`); the `#[ApiResource]` declarations of `Volume`, `News` and `Review` are merged into a single block per entity with a per-operation `uriTemplate`, with no route change (API Platform 5 renames the resources of a class declaring several of them, e.g. `Review4` as `@type` of the journals); the filters are declared on the collections only (declared on the resource, they would also filter the items). The data returned is unchanged. Documentation: as the filters are now declared as `QueryParameter` (see below), `hydra:search` no longer lists their `name[]` forms nor the comparisons of the date filters (`submissionDate[after]`…), still accepted (API Platform builds this mapping from the `#[ApiFilter]` declarations with these forms, from the `QueryParameter` declarations without them); in OpenAPI, `page` has a `minimum` of 1 and the date filters the `date` format; in the Hydra documentation (`/api/docs.jsonld`), each resource is described once (the journals were described five times).
- Requires PHP `^8.5.13` (`composer.json`): the codebase is validated against PHP 8.5.13, and the local and CI tooling (unit tests, PHPStan, Rector, Docker PHP-FPM image `php:8.5-fpm`) run on PHP 8.5. The deployment targets PHP 8.5 too: `deployVersion.sh` runs `php8.5`, the Ansible hook reloads `php8.5-fpm` (sudoers rule and server requirements updated in `docs/deployment.md`). No functional change to the API responses.
- Migrated the deprecated `SearchFilter` of the `Paper` collection (`?docid=`, `?doi=`, `?rvid=`, `?paperid=`, `?vid=`, `?sid=`, `?repoid=`, `?flag=`, `?status=`, all exact match) to the new API Platform `QueryParameter`/`ExactFilter` system declared in the `#[ApiResource]` attribute. Same behaviour.
- Migrated the deprecated `SearchFilter` of the `News`, `Page` and `User` collections to the new API Platform `QueryParameter`/`ExactFilter` system declared in the `#[ApiResource]` attribute: `News` (`?rvcode=`), `Page` (`?uid=`, `?rvcode=`, `?page_code=`) and `User` (`?userRoles.rvid=`, filtering on the review id of the `userRoles` association). Same behaviour: `rvcode` given as a list is still rejected with a 422, and the former `news_code` filter of the news, which matched no property and was ignored, is no longer declared.
- Migrated the deprecated `DateFilter` of the `Paper` collection (`?submissionDate[before/after]=`, `?publicationDate[before/after]=`) to the new API Platform `QueryParameter`/`DateFilter` system declared in the `#[ApiResource]` attribute. Same behaviour.
- Migrated the deprecated `SearchFilter` of the `Volume` collection (`?vid=`, exact match) to the new API Platform `QueryParameter`/`ExactFilter` system declared in the `#[ApiResource]` attribute. Same behaviour.
- Composer: the `requirements-checker` auto-script runs with the PHP binary running Composer (e.g. `php8.4 composer.phar install`) instead of the default `php` of the system, which could be another version without the required extensions.

### Removed
- Removed the `symfony/proxy-manager-bridge` dependency: no longer used since the migration to API Platform 5.0 (Symfony 7.4 provides its own proxy-manager runtime when needed).

## v1.4.0 - 2026-11-25

### Added
- `GET /api/journals/{code}`: the settings of the journal (`settings`, `{setting, value}` as stored) are returned again, with the same access as the settings pages of Episciences: to the chief editors, the administrators and the editorial secretaries of the journal (JWT of this journal) and to the platform administrators, without the DOI settings, returned in `doiSettings` to the platform administrators only. Absent otherwise, and never in the collection (`GET /api/journals/`). The OpenAPI documentation declares the optional JWT of the route, so that Swagger UI sends the token once authorized.
- Makefile: `make up-xdebug` starts the containers with Xdebug step-debugging enabled (`docker-compose.xdebug.yml`, port 9003), as in the other Episciences applications: every web request connects (PHP-FPM pool file `docker/php-fpm/xdebug-fpm.conf`), console commands only with `XDEBUG_TRIGGER=1`.
- Statistics of the evaluation: `withPapers=true` on `GET /api/statistics/evaluation`, and on `GET /api/statistics/` with `indicator=evaluation` (with `rvcode`), adds `reviews` to `reviews-requested` and `reviews-received`: the invitations (date of sending, answer: pending, accepted, declined or expired) or the completed reports (date of validation) counted, with the DOCID of the paper version and without the reviewers, computed with the same queries as the figures. Same access as the lists of papers, including the delegated token of Episciences (now accepted on this route); the reviews of the papers for which the user has declared a conflict of interest are not listed, their number is in `hiddenReviews`.
- `GET /api/papers/`: `scope` query parameter for the connected users (ignored in offline mode): `workspace` (default, unchanged) lists the papers opened by the role of the user in the journal of the token, `public` the papers listed in offline mode (the published papers, or the accepted ones with `only_accepted`), `all` both, as `GET /api/papers/{docid}` and Episciences. An unknown value returns a `422`.
- The journal dashboard (`GET /api/journals/stats/dashboard/{code}`) now follows the setting `displayStatistics` of the journal, as the statistics page of Episciences: hidden by default (empty or "0"), public ("1" or any other value), or reserved for the editorial secretaries of the journal ("2", and the roles above). A hidden or non-public dashboard returns a `403` instead of being computed.
- Added an internal token exchange so that Episciences can display the papers of the statistics to the journal administrators (`STATS_DELEGATION_SECRET`, disabled when not set).
- Statistics: `withPapers=true` on `GET /api/statistics/` (with `rvcode`) and on the journal dashboard (`GET /api/journals/stats/dashboard/{code}`) adds `papers`, the papers counted by each figure, to understand the figures: one DOCID by paper (its latest version), computed with the same queries as the figures (by figure for `acceptance-rate`, `nb-submissions-details` and the dashboard; for the evaluation, see the `reviews` above). Reserved for the administrators of the journal, the editorial secretaries and the platform administrators (JWT); the papers for which a journal administrator has declared a conflict of interest are not listed, their number is in `hiddenPapers`.
- Statistics: `groupBy=journal` now works with all the indicators (`nb-submissions`, `acceptance-rate`, the median delays, `evaluation`, one or several, all of them without `indicator`) on `GET /api/statistics/`, and on `GET /api/statistics/evaluation`: one item by active journal and by indicator, every active journal included (a missing count is 0, a missing rate or median is null), computed as for a single journal, with the journal code in `journal` (one query by indicator for all the journals). It was limited to a single median delay.
- Statistics: several indicators can be requested at once with `indicator[]` (`GET /api/statistics/` and `GET /api/statistics/evaluation`), returned in the requested order; it was rejected ("only one indicator can be requested at a time").
- Statistics: the median delays (`median-submission-publication`, `median-submission-acceptance`) now return `count`, the number of articles the median is computed from. `GET /api/statistics/` accepts `groupBy=journal` with one of these indicators (and without `rvcode`) to return the median of each journal in a single call, with its code in `journal`. The OpenAPI documentation describes how the delay is computed and that `year` filters on the year of publication (or acceptance) for these indicators; `unit` is now documented on `GET /api/statistics/`.
- `make openapi-lint` exports the OpenAPI specification and lints it with Redocly (`redocly.yaml`); it runs in CI.
- Added covering indexes on `PAPER_LOG` (migration `Version20261016120000`) to speed up the statistics endpoints (`GET /api/statistics/` from about 6 s to under 1 s on a full dataset).
- Added `is_public` stored generated column to `Pages` and `News` entities to optimize query filtering.
- Added regression tests for the `is_public` generated column filter.
- Added in-memory regression tests (`tests/Unit/Entity/UserRolesTest.php`) proving that `User::getRoles($rvId)` (the JWT `roles` construction path used by `JWTSubscriber`) yields the journal-scoped role (e.g. `ROLE_SECRETARY`) when the matching `USER_ROLES` row is present, is strictly scoped to its journal `rvid`, and falls back to `ROLE_USER` otherwise. This regression-tests the secretary access to the statistics paper lists.
- Added a database test (`tests/Functional/`, MySQL in CI through `TEST_DATABASE_URL`, skipped otherwise) checking that the cap of the unpaginated collections keeps the to-many fetch-joined collections complete.
- Added a kernel test (`tests/Functional/Wiring/PaginationAndParametersWiringTest.php`, without database) checking the wiring of the single-value query parameters and of the page checks: `rvcode[]=…` returns a `422` and an invalid `page` a `400` through the HTTP kernel, and the page is checked between the firewall and the read, and before the write.
- Journal dashboard (`GET /api/journals/stats/dashboard/{code}`): with `withDetails`, `details` now also gives the median delays of each year (`submissionAcceptanceTimeMedian`, `submissionPublicationTimeMedian`), in the shape of the average delays.
- Journal dashboard: the delays of each year in `details` (average and median) now give `count`, the number of articles the delay is computed from.
- Added a kernel test (`tests/Functional/Wiring/DelegatedTokenRoutesTest.php`, without database) checking that the routes accepting the delegated token of Episciences exist, on their expected path.
- Added `GET /api/journals/indexing-database/{code}` endpoint to expose indexing databases for journals ([#148](https://github.com/CCSDForge/episciences-api/pull/148)).

### Changed
- Statistics and journal dashboard: `startAfterDate` applies to the same date as the years for each figure: the date of the decision for the accepted and refused submissions and the rates, the date of publication for the published ones (the date of first submission before), so that a decision taken within the period on a submission of an earlier date is counted. The submissions, imported and awaiting-decision ones are still counted from their first submission, and the delays are unchanged.
- OpenAPI documentation of the statistics (`GET /api/statistics/`, `GET /api/statistics/acceptance-rate`, journal dashboard): explains that, by year, a decision is counted in the year it is taken, not in the year of submission, so that the accepted, refused and awaiting-decision submissions of a year do not add up to its submissions, and that the acceptance rate of a year is the share of the acceptances among the decisions taken that year. The year of `nbPublished` and `nbImportedPublished` is documented as the year of publication.
- OpenAPI documentation of the statistics: `GET /api/statistics/` lists the indicators it returns, and the journal dashboard documents the correspondence of its figures with them (`nb-submissions-details` and `nb-submissions` with `nbSubmissions`, `nbImported`, `nbPublished`, `nbAccepted`, `nbRefused`, `nbAcceptedNotYetPublished`, `nbOtherStatus`; `acceptance-rate` with `rates.acceptance`). The year of the published articles of `nb-submissions-details` is documented as the year of publication. `startAfterDate` documents the date it applies to for each indicator; `GET /api/statistics/acceptance-rate` documents its formula; `GET /api/statistics/nb-submissions` no longer mentions an unsupported `withDetails` parameter.
- Pages and news: the visibility is read from the `visibility_set` (pages) and `visibility_enum` (news) columns of Episciences instead of the former JSON `visibility` column: a page or a news is public only when its visibility is exactly `public`. The `visibility` property returned is unchanged (an array). Migration `Version20261112120000` drops the `is_public` generated columns of `pages` and `news`, and `Version20260527000000` no longer creates them. Requires the Episciences migration that adds these columns, in this order: run its phases 1 and 2 (new columns) before deploying the API, and its phase 4 (drop of the JSON `visibility` column) only after.
- Makefile: the Docker lifecycle targets are named as in the other Episciences applications: `make up`, `up-ci`, `down`, `down-ci`, `restart`, `logs`, `status` and `enter-container-php` replace `make docker-up`, `docker-up-ci`, `docker-down`, `docker-down-ci`, `docker-restart`, `docker-logs`, `docker-status` and `docker-shell`.
- Updated the dependencies (Symfony 7.4.22, API Platform 4.18).
- Journal dashboard (`GET /api/journals/stats/dashboard/{code}`): the average delays (`submissionAcceptanceTime`, `submissionPublicationTime`) are now the mean of the delays of the articles, as the median delays, instead of a mean of the yearly averages (and, without journal, of the averages of each journal), which gave the same weight to a year (or a journal) of a few articles as to one of many. The figure changes when the articles are spread over several years or journals; the average of each year in `details` is unchanged.
- The Doctrine mapping of `USER_INVITATION` and `USER_ASSIGNMENT` declares their indexes of Episciences used by the statistics of the evaluation (`AID_SENDING_DATE`, `INVITATION_ID`), and no longer two `TOKEN` indexes missing from the database. No migration: the indexes already exist.
- `GET /api/papers` and `GET /api/papers/{docid}` for the editors, copy editors and reviewers: the papers they are assigned to are computed once from their assignments instead of for every paper of the journal (from about 135 ms to under 10 ms for a journal of 4,500 papers).
- OpenAPI documentation: the paginated collections document the 400 response returned for an invalid pagination parameter (e.g. `page` lower than 1).
- Paginated collections (Doctrine, state providers and controllers alike, e.g. `GET /api/papers/`, `/api/volumes`, `/api/browse/authors/`, `/api/journals/boards/{code}`): only an existing page may be requested. A `page` that is not written as a positive integer (e.g. `2abc`, `1.5`, or `01` with a leading zero) returns a `400` instead of being truncated to an integer, and a page after the last one returns a `404` instead of an empty page, as the browse, search and statistics collections already did; the first page always exists, even empty. The page is ignored without pagination (`pagination=false`). The OpenAPI documentation of the collections gives the `404`. `GET /api/journals/boards/{code}` now honours `page` and `itemsPerPage` without `pagination` in the query, and `pagination=false`; `GET /api/journals/indexing-database/{code}` likewise returns the complete collection without pagination (`pagination=false`), the page being ignored as for the other collections.
- OpenAPI documentation: the 4xx responses (except the 401 of the JWT authentication) describe their body (`Error` schemas), as the responses documented by API Platform; the 404 of the journal statistics keeps its body. The journal dashboard documents its 403 (`displayStatistics` setting).
- OpenAPI documentation of the statistics (`/api/statistics/*`, `/api/journals/stats/*`): the 422 response lists the filters rejected when invalid (`year`, `startAfterDate`...); the 404 response is the one of an unknown journal.
- OpenAPI documentation: the `info` object gives the license of the API (GNU General Public License v3.0).
- Statistics: a median computed from no value (e.g. no article in the period) is `null` without being logged as a critical error.
- Statistics without journal (`GET /api/statistics/*` without `rvcode`, `groupBy=journal`, the years of `hydra:range`) only take into account the active journals, as the statistics of a journal (a disabled journal cannot be requested).
- OpenAPI documentation of the statistics: the `year` parameter is described for each indicator (year of submission, of the decision, of publication or acceptance, or of the invitation or report), instead of "The Year of submission" everywhere. No change in the computed figures.
- OpenAPI documentation of the journal statistics (`/api/journals/stats/*`): the `year` parameter says which date it filters on (year of submission, of acceptance, of publication, or of each figure for the dashboard), instead of "The Year of submission" everywhere. `indicator` lists its possible values and the empty default values of `rvcode` and `indicator` are removed. No change in the computed figures.
- `GET /api/news/` and `GET /api/news/{id}`: the `creator` is embedded without its IRI (`screenName` only).
- JSON-LD: the objects without an item operation (`GET /api/browse/authors/`, `GET /api/browse/authors-search/{author_fullname}`, `GET /api/search/`, `GET /api/journals/stats/*`, embedded objects such as the journal settings) no longer have a generated `@id` (`/api/.well-known/genid/...`, not dereferenceable and different on every request): they are blank nodes.
- The OpenAPI documentation (`/api/docs`) no longer declares `bearerAuth` as required on the purely public and "double mode" endpoints: `journals/`, `journals/{code}`, `journals/front/configuration` are documented as public, and `papers`, `volumes` and `sections` (item and collection) as publicly readable with an optional JWT that enlarges/restricts the returned scope according to the role (a note documents this behaviour on each operation; the optional `bearerAuth` requirement and the `401` returned for an invalid or expired token are declared, so that Swagger UI sends the token once authorized). Only `/me`, `/users` and `/users/{uid}` still require a JWT.
- The OpenAPI schemas now document, on each response property, the confidentiality of the role-conditioned fields (mirroring the `#[ApiProperty(security: ...)]` declarations): the `papers_manage`-gated fields of `Paper` (`flag`, `user`, `assignments`, `editors`, `reviewers`, `copyEditors`, `coAuthors`, `conflicts`), the `settings` of `Volume`/`Section` (ROLE_SECRETARY), the `username` of `User` (ROLE_MEMBER) and its `registrationDate`/`modificationDate`/`isValid` (ROLE_EPIADMIN), and the `status`/`creation`/`piwikid` of `Review` (ROLE_EPIADMIN).
- OpenAPI documentation: the `info` summary, description and `contact` (`Episciences - CCSD`) describe the API and its audience; the resource and entity operations (`/api/login`, `/api/token/refresh`, `Search`, `Browse`, `Statistic`, `News`, `Page`, `Volume`, `Section`, `Paper`, `User` and `Review`) get a rich `description`, and the `Credentials`/`Token`/`RefreshTokenCredential` and business resources (`Search`, `Browse`, `Statistic`, `News`, `Page`, `Volume`, `Section`, `Paper`, `User`, `Review`) document their properties (units, semantics) with examples for the dates and the audience arrays (`visibility`); the French `Review::subtitle` description is now in English. The descriptions of the MCP tools already in `src/Resource/` (Browse, Search) are reused. No change in the computed figures or responses.
- `GET /api/journals/boards/{code}`: the board members are returned as `BoardMember` objects (no longer `User` resources) and no longer include `uid`, `uuid` and `email`; their `id` is their position in the list (display key only), the list being sorted by last name, first name then account. The `committee` of volumes and sections no longer includes `uuid`.
- Merged the fragmented OpenAPI `Statistics | UX` tag into the canonical `Statistics` tag (`src/Resource/Statistic.php`).
- Replaced non-indexed `JSON_EXTRACT` visibility filter with the new `is_public` column in Doctrine queries.
- Migrated codebase to PHP 8.4: applied Rector transformations (explicit nullable parameter types, typed properties, Doctrine `Types::*` constants, PHP 8.4 `RoundingMode`/`#[\Deprecated]` features) to fix PHP 8.4 deprecations.
- Migrated to API Platform 4.3: updated `api-platform/core` to `^4.3`, removed legacy config keys (`keep_legacy_inflector`, `item_Operations`, `collection_Operations`), switched `UrlGeneratorInterface` to the `ApiPlatform\Metadata` namespace, moved `ApiPlatform\Exception\RuntimeException` to `ApiPlatform\Metadata\Exception\RuntimeException`, and converted OpenAPI operation `output`/`responses` from arrays to proper `ApiPlatform\OpenApi\Model` objects.
- Journal dashboard statistics (`withDetails`): the submissions are counted by year and by repository in grouped queries instead of one query per year and per repository (92 queries down to 29 for a journal with 11 years of activity).
- Migrated to Doctrine ORM 3.7: updated `doctrine/orm` constraint from `^2.14` to `^3.7` and aligned unit test mocks (mocked `Doctrine\DBAL\Exception` and `Doctrine\ORM\Query` instances) with the new ORM/DBAL APIs.
- Upgraded `doctrine/dbal` to `^4.4`.
- CI runs the tests against MySQL 8.4 (was 8.0), with `DATABASE_SERVER_VERSION` set accordingly.
- Journal dashboard and statistics: removed the dead `reformatSubmissionsData()` and `getPercentages()` helpers of `Stats`, and normalized the `$values` array-key spacing. No change in the computed figures.
- `Stats` service: typed the parameters and return types of the public methods, documented them (English PHPDoc with array generics) and translated the remaining French comments into English; repository variables keep their `@var` annotations so that the custom repository methods remain type-resolvable. No change in the computed figures.
- Statistics (`/api/statistics/*`, `/api/journals/stats/*`): an invalid filter (`year`, `startAfterDate`, `status`, `indicator`, `unit`, `groupBy`, `withPapers`), a combination of filters not available (e.g. `groupBy` with `rvcode`) or, on `/api/journals/stats/*`, an unknown parameter now returns a 422 error instead of a 404, with the body of the validation errors (`violations`, one by parameter), as the query parameters validated by API Platform. A 404 is still returned for an unknown journal.
- Unused code removed: the `YearFilter` API filter (used by no resource), `UserAssignmentRepository::findInvitationsQuery()` and the `docId` and `uid` options of `UserInvitationRepository::getReviewsRequested()`.
- Statistics of the evaluation: `reviews-requested` only counts the invitations for a paper: an invitation without paper (e.g. `ITEMID = 0`) is no longer counted, so that each invitation counted can be listed by `withPapers`. A pending invitation past its expiration date is still counted.
- Journal dashboard: the average and the median delays are computed from the same delay of each article, in two queries instead of four.
- Statistics: the average delays are always computed from the delay of each article, as the median delays (same figures): the SQL query of the average delays is removed.
- Statistics: the delay of each article is computed with a Doctrine query instead of a hand-written SQL query (same figures), in a single reading of the history of the articles (faster without journal).
- Statistics: the papers accepted, published or refused the year of their submission (`*SubmittedSameYear`) are counted with a Doctrine query instead of a hand-written SQL query (same figures), only for the requested journal (several times faster).
- The editors of the sections and of the volumes (`committee`) and the sections assigned to the editors of the boards are read with Doctrine queries instead of hand-written SQL queries. Without editor, the assigned sections are now an empty list instead of an error.
- The editors of the sections (`committee`): a failed query is now logged, as for the volumes, instead of raising a PHP notice.
- `make test-db` runs the database tests (`tests/Functional`, skipped without `TEST_DATABASE_URL`) locally, against a throwaway MySQL 8.4 container.
- The sorted papers of the volumes are read with two Doctrine queries (the papers of the volume, the papers attached to it) instead of a hand-written SQL query with UNION ALL (same papers, in the same order).
- `GET /api/statistics/`: the numbers of submissions, imported and submitted papers are counted in a single query instead of three.
- The restrictions and filters applied to the items and collections (`AppQueryItemCollectionExtension`) are split into smaller methods, without change in the queries (same conditions, parameters and order).
- OpenAPI documentation: each filter taking several values is documented once, as `name[]` (e.g. `year[]`), instead of a `name` / `name[]` pair, with the same syntax note everywhere (`year[]=…&year[]=…`, or `year=…` for a single one). The papers `type` and `year` filters were documented with a repeated `year=` that only keeps the last value. The journal code (`rvcode`, `code`) has the same description everywhere and is only documented as a single value; the median delays document the accepted values of `unit`. The API itself is unchanged: `year=2024` is still accepted.
- OpenAPI documentation: the parameters of the search and date filters (e.g. `rvid[]`, `status[]`, `submissionDate[before]` on the papers, `page_code[]` on the pages) now have a description.
- Tests and CHANGELOG: fictitious journal codes only.

### Removed
- Internal: the counting methods of `PapersRepository` and `PaperLogRepository` no longer used since the statistics are counted by submission (`countSubmissionsByYear`, `countSubmissionsByFlag`, `getSubmissionsAwaitingDecision`, `getAcceptedByYear`, `getAcceptedByJournal`, …), with their tests, and the unused `$excludeTmpVersions` parameter of `Stats::getSubmissionsStat()`. No change to the API responses.
- Internal: `PaperLogRepository::getPublished()`, `getPublishedByYear()`, `getPublishedPaperIds()` and their history queries, `PapersRepository::submissionsQuery()` and `getSubmissionPaperIds()`, no longer used since the published papers are counted by submission; the publication rate now requires the published total. No change to the API responses besides the published figures (see Fixed).
- Internal: `PaperLogRepository::getAccepted()`, `getRefused()`, the accepted, refused and accepted-not-yet-published lists of `getPaperIds()` (now `getPublishedPaperIds()`) and the integer `getSubmissions()`, no longer used since the accepted and refused submissions are counted by submission; the rates now require the accepted and refused totals instead of falling back to the history. `Stats::countByYearAndRepository()` moved to `SubmissionFigures`. No change to the API responses.
- `GET /api/journals/` no longer exposes the `settings` field of the journals (a raw `REVIEW_SETTING` `{setting, value}` array, without external consumer), nor `GET /api/journals/{code}` publicly (see `settings` in Added). The settings still work internally via `Review::getSetting()`. They have no public equivalent: `GET /api/journals/front/configuration` returns the configuration of the front-end (`JOURNAL_SETTING`), not the settings of the journal.

### Fixed
- Statistics: `year` on `GET /api/statistics/` and its routes (`evaluation`, `nb-submissions`, …) now accepts the years of the imported papers too, as the years of the journal dashboard (`relevantYears`): a year with only imported papers returned a `422` ("Invalid year(s)") instead of its figures (0 reviews). The `years` of `hydra:range` follow, and the OpenAPI documentation of `year` now gives the accepted years.
- Statistics: the published papers (`nbPublished` and `nbImportedPublished` of the dashboard, `published` of `submissionsByYear`, `totalPublished` and `totalImportedPublished`, `published` of `nb-submissions-details`, the publication rate and their `withPapers` lists) are counted by submission, as the other figures, instead of from the history: the submissions whose current status is published, by year of their publication date (instead of the date of the status change in the history), so that the published and imported published submissions add up to `totalPublished`. A year with publications but no other activity is listed in `submissionsByYear`. The `withPapers` lists of these figures give the version each submission ends with.
- Statistics: the submissions accepted, refused or published the year of their first submission (`totalAcceptedSubmittedSameYear`, `totalRefusedSubmittedSameYear`, `totalPublishedSubmittedSameYear` of the dashboard, `acceptedSubmittedSameYear` of `submissionsByYear`) are counted by submission, as `nbAccepted` and `nbRefused`: an acceptance of the temporary version is an acceptance, the year of the decision is the one of the last decision (or of the publication without acceptance in the history), a submission accepted then refused is refused only, and a paper refused then submitted again is two submissions. A figure of a year is thus at most the accepted (or refused) submissions of this year.
- JSON-LD: the embedded objects that are not API resources (e.g. `userRoles` in `GET /api/me`) no longer have a generated `@id` (`/api/.well-known/genid/...`) either: they are blank nodes.
- Statistics (`GET /api/journals/stats/dashboard/{code}`, `GET /api/journals/stats/nb-submissions/{code}`, `GET /api/statistics/` with `nb-submissions`, `acceptance-rate` and `nb-submissions-details`, and their `withPapers` lists): the figures count submissions, as the list of papers of the journal in Episciences, instead of papers (PAPERID). A refused paper that the journal accepts to receive again keeps its row and its new submission is a new row with the same PAPERID: the two submissions were merged, so that the total was lower than the list of papers, and a paper refused then submitted again and accepted was counted as accepted and as refused. Each submission now falls into a single category, from its last decision (the current status first: published is accepted, refused is refused), so that, without year, submissions = imported + accepted + refused + awaiting a decision; an article accepted, then refused, is refused only (acceptance and refusal rates change accordingly). A submission is imported only if all its versions are (some papers reviewed in the journal have an imported last version). By year, the accepted and refused submissions are still those decided in the year. The lists give the version each submission ends with (a refused submission was listed as the latest version of its paper). The published papers and the delays are unchanged.
- Statistics by year (`submissionsByYear` of the dashboard and of `nb-submissions` with `withDetails`): a year with accepted or refused submissions but no new submission is listed, so that the accepted and refused submissions by year add up to their totals; a submission published without acceptance in the history (published from a copy editing status, or old data) is accepted in the year of its publication, instead of in no year. `relevantYears` still lists the years of submission.
- OpenAPI documentation of the paginated collections: the `404` of a journal collection (e.g. `/api/volumes`, `/api/papers/`) also gives the page after the last one ("Journal not found, or page after the last one"), instead of the journal only; the collections served by a controller (`/api/journals/boards/{code}`, `/api/journals/indexing-database/{code}`) now document the `400` of an invalid page and this `404`.
- OpenAPI documentation of `GET /api/statistics/evaluation`: the JWT is optional (anonymous or bearer, with the `401` of an invalid token), as on `GET /api/statistics/`, for `withPapers`; Swagger UI now sends the token once authorized.
- `GET /api/journals/boards/{code}` and `GET /api/journals/indexing-database/{code}`: a page too large for its offset (e.g. `page=9223372036854775807`) returns a `400` ("Page parameter is too large."), as the other collections, instead of a `500`.
- Statistics (`/api/statistics/*`, `/api/journals/stats/*`): an unknown query parameter with a numeric name (e.g. `?0=x`) returns a `422`, as the other unknown parameters, instead of a `500`.
- Journal dashboard (`GET /api/journals/stats/dashboard/{code}`): without any submission for the requested filters (e.g. a year without submission), the dashboard returns a `404` again, instead of a `422` rejecting the valid filters.
- `GET /api/statistics/` with several `flag[]` values: the submissions are counted for each of them, instead of a `500`.
- `GET /api/papers/` with `only_accepted=true` for a connected user: the accepted papers are sorted by modification date (most recent first), as in offline mode, whatever the role and the `scope`; they were sorted by submission date for the editorial roles.
- Statistics of the evaluation (`GET /api/statistics/evaluation`, `evaluation` of `GET /api/statistics/`): `reviews-requested` counts the invitations sent to the reviewers whatever their answer (pending, accepted or declined; the cancelled ones are left out), once each; it only counted the invitations still pending. `startAfterDate` is now applied to the three indicators (date of the invitation or of the report), as to the other statistics; it was accepted but ignored.
- Statistics of the evaluation: a report is dated by its validation (its latest save, `UPDATE_DATE`, for a completed report) instead of its creation, for `year` and `startAfterDate`: a report started in December and validated in January is counted in January. `median-reviews-number` is computed by article, all its versions together, instead of by version (a revised article was counted once by version, with fewer reports each). With `year` or `startAfterDate`, it only counts the reports validated in the period: an article whose reports were validated in different years counts a part of its reports in each year.
- The role hierarchy follows the one of Episciences, with the role ids of the journals: a secretary is no longer a copy editor nor a webmaster, a guest editor is a reviewer, and every role of a journal is a connected member. The members whose only roles were `scientific_advisory_board`, `advisory_board`, `managing_editor`, `handling_editor` or `former_member` (missing or misnamed in the hierarchy) are now authenticated users: `GET /api/me` returned them a `403`.
- Papers voter: as on the member page of Episciences, the author of a paper always views its details (`papers_view`), even with an editorial role in conflict of interest.
- Papers voter: as on the page of a paper in Episciences, the editors (copy editors) not assigned to it view its details (`papers_view`) when the journal sets `encapsulateEditors` (`encapsulateCopyEditors`) to "0"; managing it still requires being assigned to it.
- `GET /api/papers`: the copy editors see the papers they are assigned to; their role is `ROLE_COPYEDITOR` (role id `copyeditor`), also in the role hierarchy, instead of `ROLE_COPY_EDITOR`, which no user held.
- `GET /api/papers` and `GET /api/papers/{docid}`: as on Episciences, a connected author also reads the papers of their journal of which they are a co-author, not only those they submitted, whatever their other roles: the editors, copy editors, guest editors and reviewers limited to the papers they are assigned to no longer lose their own papers.
- `GET /api/papers` and `GET /api/papers/{docid}`: as on Episciences, an editor (copy editor) reads every paper of their journal when it sets `encapsulateEditors` (`encapsulateCopyEditors`) to "0", and only the papers they are assigned to otherwise (a setting never saved counts as restrictive).
- `GET /api/papers/{docid}`: as on Episciences, a published (or accepted) paper is readable by every connected user, whatever the journal of their token, as in offline mode (it returned a `404` while readable anonymously); its confidential fields stay reserved to the users allowed to manage it. By default, `GET /api/papers` keeps listing, with a token, the papers opened by the role of the user (see its `scope` parameter).
- `GET /api/papers`, `GET /api/papers/{docid}` and papers voter: as on Episciences, the editors and copy editors currently assigned to the latest version of a paper also read and handle its previous versions.
- Journal dashboard (`/api/journals/stats/dashboard/{code}`) and `get_journal_dashboard`: with a single `year` filter (e.g. `2017`), the delay figures of a specific journal returned a `500` error (`Cannot access offset of type array on array`); the per-journal delay is now computed from the rows of the requested year(s) and returned. The all-platform delay by year also handles a `year` sent as an array.
- Journal dashboard and statistics without journal (`rvcode` omitted, `groupBy=journal`): the "accepted submitted same year" figure (and the accepted/published/refused submissions submitted the same year) is now summed per year across the journals, instead of being keyed by a `null` journal id which produced no per-year value.
- Statistics and journal dashboard: the submission date of a paper is the one of its first version (the oldest of its versions): a paper whose versions were submitted in different years is counted once, in the year of its first submission (`year`, `startAfterDate`, counts by year, lists of `withPapers`), so that the years add up to the total. The submissions by repository (`withDetails`) ignore the temporary versions (local repository) and count a paper in the repository of its first other version.
- Journal dashboard (`/api/journals/stats/dashboard/{code}`): `nbOtherStatus` and the `others` of each year (`withDetails`) are now the number of articles awaiting an editorial decision, counted directly by submission date, as `being-to-publish.other-status` of the statistics. They were the submissions minus the acceptances and refusals of the period.
- Statistics without start date: removed a PHP deprecation (`DateTime::createFromFormat()` called with `null`).
- Statistics and journal dashboard: with several years, the accepted, refused, published and accepted-not-yet-published totals (also with `groupBy=journal`) count each paper once (as `withPapers`), instead of adding up the counts of each year; the counts by year are unchanged.
- Statistics and journal dashboard: the accepted articles not yet published (`being-to-publish.accepted`, `nbAcceptedNotYetPublished`) now include the abandoned ones, an abandoned article being only paused.
- Statistics (`nb-submissions-details`): `being-to-publish.other-status` is now the number of submitted articles still awaiting an editorial decision (neither published, accepted nor refused, deleted nor removed; abandoned articles, only paused, are counted; imported articles ignored), counted by submission date. It was the difference between the submissions of the period and the decisions of the period, which mixed two populations when filtered by year (e.g. 20 instead of 91 for one journal and the current year).
- Statistics (`GET /api/statistics/*`): the statistics are blank nodes (no `@id`), a value computed from the filters of the request (journal, years, unit...) not being a resource of its own; every item had the IRI `/api/statistics/nb-submissions`, whatever its indicator.
- `GET /api/volumes` filtered by journal: `hydra:totalPublishedArticles` did not count the papers only published in secondary volumes.
- `GET /api/volumes` and `GET /api/sections` without journal filter: `hydra:totalPublishedArticles` was `null`.
- `GET /api/volumes` filtered by year: `hydra:totalPublishedArticles` ignored the volumes whose year is a range (e.g. "2024-2025"), which are listed.
- `GET /api/journals/boards/{code}`: the sections assigned to the board members returned `totalPublishedArticles` = 0; the number of published articles is now counted by the assigned sections query, without loading the papers.
- Fixed the Doctrine mappings that made the schema tools fail (`doctrine:schema:create`, schema comparison): string `unsigned` option of `UserInvitationAnswer`, MySQL `ENUM` columns mapped as strings of length 0 (now the DBAL `enum` type), unused `LegacyNews` entity clashing with the `news` table, `ReviewSetting` primary key and `VALUE` type, index typos (`UserAssignment`), nonexistent indexes (`Paper.RECORD`, unique `news.uid`), join column order to `VolumePaperPosition`. No database change; same API responses.
- The migrations `Version20260527000000` and `Version20261016120000` can be re-run after a partial failure: each step checks the existing schema. `Version20261016120000` caps the lock wait on `PAPER_LOG` (10 s), and the down migration of `Version20260527000000` no longer restores the erroneous unique constraints of `pages` and `news`.
- `PaperLog` now declares the existing `PAPER_LOG` indexes, so the schema tools no longer propose to drop them.
- `/api/statistics/*`: the `indicator[]` form (documented) is accepted again (a single indicator), and an invalid `startAfterDate` (expected format: `YYYY-MM-DD`) or `unit` is now rejected with a clear message instead of a server error or an ignored value; an empty `unit` falls back to `week`.
- `/api/journals/stats/*` (dashboard, submissions, delays, users): an invalid `startAfterDate` is now rejected (`422`) like on `/api/statistics/*`, instead of being ignored (or a server error when sent as an array); an empty value is still ignored. The OpenAPI documentation of the parameter is fixed accordingly.
- `GET /api/journals/stats/nb-submissions/{code}?withDetails`: `submissionsByYear[*].imported` now counts the imported submissions of each year (it repeated the total of all the years).
- An invalid pagination parameter (`page` lower than 1, negative `itemsPerPage`) now returns a `400` error instead of a server error.
- `GET /api/volumes/{vid}` : the `rvcode` journal is now taken into account, a volume of another journal is no longer returned (`404`).
- `GET /api/journals/stats/nb-submissions/{code}`: the documented `startAfterDate` filter is now accepted (it returned a `404` error), and ignored when its format is wrong; `status` is no longer listed twice in the available filters.
- `GET /api/browse/authors/` : the letter `O` no longer includes the authors listed under `others`.
- Fixed OpenAPI spec: documented summaries, required request bodies and `401` responses for authentication endpoints, removed the bearer requirement from the token refresh endpoint, replaced the placeholder `operationId` of `GET /api/browse/authors/` and the OpenAPI 3.0 `nullable` keyword.
- Fixed OpenAPI spec: documented `401` responses on bearer-secured operations, removed unreferenced component schemas, aligned the front configuration schema with the journal settings schema (property names, types and missing properties), clarified the citations permission endpoint description.
- Fixed OpenAPI spec to match the returned JSON: translated texts (`title`, `content`, `titles`, `descriptions`, `link`) documented as objects indexed by language, `vol_type` as an array, paper `document` and user `additionalProfileInformation` as objects, `userRoles[].user` as an IRI, statistics `value`, `details`, `availableFilters` and `requestedFilters` types, boolean response of the citations permission endpoint; documented `text/xml` for the feeds, the export media types and formats, and `404` responses for unknown journals.
- Fixed OpenAPI spec to match the returned JSON: board members documented as users (`GET /api/journals/boards/{code}`), author facets of `GET /api/browse/authors/`, the `proceedings` volume type, the volume papers, the user `webSites`, the `value` of the dashboard and delay statistics, and the `committee`, `totalPublishedArticles` and `hydra:totalPublishedArticles` properties of the JSON-LD volumes and sections.
- Fixed OpenAPI spec validation (Redocly): documented the schema of the `year`, `startAfterDate`, `withDetails` and `documentId` query parameters, replaced the invalid `datetime` type; added a `redocly.yaml` allowing the trailing slash of the collection routes.
- Removed the `text/html` format from `GET /api/me`, `GET /api/journals/boards/{code}` and `GET /api/journals/indexing-database/{code}`, which returned a server error for this format; the feeds also accept `Accept: text/xml`, and the export `text/plain` and `text/xml`.
- Fixed invalid `UniqueConstraints` on `pages` and `news` tables.
- Fixed `/api/docs.json` returning 404 (`Format "json" is not supported`) since API Platform 4.3, whose default `docs_formats` no longer include `json`: the documentation formats are now declared explicitly in `config/packages/api_platform.yaml`, restoring the OpenAPI JSON on `/api/docs.json`.
- Made migration `Version20260527000000` idempotent: indexes are only dropped if they exist and the `is_public` columns/indexes only created if missing, so it no longer fails on databases where `news` has no `rvcode` index and can be re-run after a partial failure.
- Fixed Swagger UI template (`templates/bundles/ApiPlatformBundle/SwaggerUi/index.html.twig`) for API Platform 4.3: replaced the removed `app.request.attributes.get('_route')` usage with `originalRoute`/`originalRouteParams` and removed the removed `graphQlPlaygroundEnabled` variable (GraphQL Playground).
- Fixed CI `docker-validate` failure: the Doctrine mapping check now runs as `root` in the container so the kernel can create its cache directory (default `CACHE_PATH="/var/cache/"` is not writable by the non-root `DOCKER_USER`); ownership of the cache/log directories is then restored to the non-root user so subsequent steps (e.g. `docker-test-coverage`) can still write to them.
- Fixed the `test` environment, where the kernel could not boot: `config/bundles.php` registered `WebProfilerBundle` and `DoctrineFixturesBundle` under a corrupted `'ApiCollectionNormalizer.php'` environment key instead of `'test'` (`Container extension "web_profiler" is not registered`), and `config/packages/test/framework.yaml` used the `framework.session.storage_id` option, removed in Symfony 6 (replaced by `storage_factory_id`).
- Fixed `GET /api/volumes` performance (N+1): the papers of all the volumes of the page are now fetched in a single query (`VolumeRepository::fetchSortedPapersByVolumes()`), filtered in `WHERE` instead of a `HAVING` applied after a full scan of `PAPERS` for each volume (~10 s → ~0.4 s for a 30-volume page). Papers of a secondary volume are now sorted by their position in that volume (was the position in their primary volume), and when several versions of a paper are attached to a volume, the latest one is kept (was arbitrary).
- Fixed statistics performance (journal dashboard, `/api/statistics`): the `PAPER_LOG` counters by year (accepted, refused, published, accepted not yet published) are computed in one grouped query instead of one query per year; year-independent queries were moved out of the loop; rates reuse the totals already computed; the "accepted not yet published" `NOT EXISTS` no longer uses an `OR` on the status (it caused a full scan of `PAPER_LOG`). Dashboard with details: ~88 s → ~11 s on a large journal, same results.
- Fixed operator precedence in the delay statistics query (`status = 4 OR status = 25 AND rvid = …`): the journal filter is now applied to both statuses.
- Fixed `GET /api/papers` memory usage: the collection now loads only the `PAPERS` columns serialized in the `read:Papers` group (list derived from the serializer metadata), so the heavy `RECORD` and `DOCUMENT` columns are no longer hydrated (`?pagination=false` exhausted the PHP memory limit).
- Fixed `GET /api/sections` memory usage: the papers fetch-joined in the sections are now loaded partially too (identifier, `paperid`, `rvid`, `status`), without `RECORD` and `DOCUMENT` (230 → 62 MiB for the 109 public sections, 276 → 70 MiB for a journal's 13 sections as secretary; same responses).
- Fixed possible out of memory errors on the Doctrine collections requested without pagination (`?pagination=false`): they are now capped to the global maximum number of items per page (1000), and a truncated response holds the `X-Truncated-Max-Items` header (exposed through CORS). With a to-many join (journals, sections, users), the limit applies to the root entities, so the nested collections stay complete.
- Fixed possible out of memory errors on `GET /api/volumes?pagination=false`: the volumes are capped like the Doctrine collections (1000, `X-Truncated-Max-Items` header when truncated).
- The Solr collections requested without pagination (`/api/search/`, `/api/browse/authors/`, `/api/browse/authors-search/{author_fullname}`, `/api/statistics/`, `/api/statistics/evaluation`) now also hold the `X-Truncated-Max-Items` header when capped.
- Fixed `GET /api/browse/authors-search/{author_fullname}` returning at most 10 papers (Solr default `rows`): up to 1000 are now requested, like the other Solr collections. When paginated, only the requested page is now fetched from Solr (`start`, `rows`) — so results beyond 1000 are reachable too — and `hydra:totalItems` is the Solr `numFound` (the page default size is 30 like the other collections).
- The OpenAPI documentation (`/api/docs`) describes the cap of the collections requested without pagination on the `pagination` parameter, and the `X-Truncated-Max-Items` response header.
- Fixed the JSON-LD collections requested without pagination (`?pagination=false`): they were serialized as a plain list whose items had the collection URI as `@id` and lacked their nested data (e.g. journal settings, volume papers). They are now Hydra collections (`hydra:member`, `hydra:totalItems`…) with the same items as the paginated responses. Breaking change for the clients reading a plain list.
- Fixed the paginated search (`/api/search/`): only the first 1000 Solr results were fetched then paginated in PHP, so `hydra:totalItems` was at most 1000 and the next results were unreachable. Only the requested page is now fetched from Solr (`start`, `rows`), and `hydra:totalItems` is the Solr `numFound`.
- The paginated search (`/api/search/`) without `itemsPerPage` now returns pages of the default size (30), like the other collections, instead of the maximum (1000). Without pagination, at most 1000 results are still returned.
- The paginated authors browsing (`/api/browse/authors/`) without `itemsPerPage` now returns pages of the default size (30) instead of 1000.
- Fixed the paginated authors browsing (`/api/browse/authors/`): only the first 1000 authors (Solr facet limit) were fetched then paginated in PHP, so the next authors were unreachable. Only the requested page is now fetched from Solr (JSON Facet API: `offset`, `limit`), and `hydra:totalItems` is the real number of authors (`numBuckets`). With the `search` filter, the matching authors are all fetched then paginated.
- `GET /api/papers/` in connected mode: the `rvcode` and `year` filters are now applied, and the papers of an author are scoped to the journal of the token; the connected behavior is documented.
- A journal code (`rvcode`, `code`), search terms (`terms`) or author letter (`letter`) given as a list (e.g. `rvcode[]=…`) now returns a 422 error instead of a server error, and a pagination parameter (`page`, `itemsPerPage`, `pagination`) or `only_accepted` given as a list a 422 error instead of being ignored: these parameters take a single value. They are validated by API Platform as query parameters (`QueryParameter`), as `scope`. In OpenAPI, the 422 is documented with the schema of the validation errors (`ConstraintViolation`, with the `violations`) and lists the parameters concerned on each operation, `scope` included.
- Papers: a temporary reviewer (invited without account) is under the key `tmp_<id>` in the reviewers of a paper (`reviewers`), as in Episciences, and its assignments no longer count as the current assignments of the user of the same uid: its id comes from another table than the uid of the users.
- Statistics of the evaluation: `reviews-requested` counts each invitation once, with its current status: an answer or a cancellation adds a row to the invitations with the same assignment, which was counted as another invitation (the first one remaining pending). The figures are lower, an invitation cancelled after an answer is no longer counted, and an answered invitation is no longer counted as pending. An invitation cancelled by an assignment only (the invitations without answer of an accepted paper) is cancelled too.
- The editors of the sections and of the volumes (`committee`) and the sections assigned to the editors of the boards: an editor whose latest assignment to the section (or volume) is inactive is no longer listed, even if an earlier assignment has the same date as the latest assignment of another editor.
- Journal dashboard (`GET /api/journals/stats/dashboard/{code}`): several years (`year[]=…&year[]=…`) no longer return a `500`, for the submissions and the published articles.
- Statistics: `startAfterDate` is inclusive for the accepted, refused and published papers, as for the submissions and the delays (a paper first submitted at midnight of that date was left out). The OpenAPI documentation of `startAfterDate` now states that the date is included.
- `make test-db` fails with a clear message when the database does not start, and the container is stopped when the run is interrupted.
- Statistics (`/api/statistics/*`): a nested list in `year`, `status`, `indicator` or `flag` (e.g. `year[0][]=2024`) returns a `422` ("A string is expected."), instead of a `500`.
- Statistics (`/api/statistics/*`) of a journal without any submission (e.g. a new journal): the available years are empty, instead of a `500` (`range()` called with `null`).
- Papers: when two versions of a paper have the same date, the latest version is the one of the latest DOCID, for the details of a paper and the lists of papers alike.

### Security
- Reduce the user data exposed by the public endpoints.
- Tighten the access checks of the papers and of their confidential fields (`GET /api/papers`, `GET /api/papers/{docid}`), aligned with Episciences.
- Harden the validation of the statistics and journal dashboard filters.
- Upgraded `symfony/expression-language` from 7.4.18 to 7.4.21 (CVE-2026-109449: unbounded nesting in the expression parser lets untrusted expressions crash the process).
- Raised the required PHP version to 8.4.27 (`require` and Composer platform), required by `roave/security-advisories`: an older PHP is now rejected at runtime, from the CLI and from PHP-FPM; upgraded `api-platform/core` to v4.4.6 and `composer/semver` to 3.5.2.
- Raised the required PHP version to 8.4.28 (`require` and Composer platform), required by `roave/security-advisories`, and updated the dependencies (`api-platform/core` v4.4.10, Symfony 7.4.24, Twig 3.31.1, Monolog 3.13.0).

## v1.3.1 2026-09-22
### Fixed
- Sections collection (`GET /api/sections`) is now sorted by ascending `position` within each journal (was sorted by descending identifier); `position` is now exposed in section outputs.
- Relative `CACHE_PATH` / `LOG_PATH` values (local Docker setup) are now resolved against the project directory instead of the current working directory, so PHP-FPM and `bin/console` share the same cache and log directories.
- `CACHE_PATH` / `LOG_PATH` are also read from real environment variables (`$_SERVER`), and are normalized (a missing trailing slash on `CACHE_PATH` no longer yields `var/cachedev`).
- CI: `make docker-test-coverage` now generates the `coverage.xml` Clover report expected by the workflow.
## v1.3.0 2026-07-15
### Added
- New endpoint "/api/journals/front/configuration?code=rvcode": To retrieve the public interface configuration for sites migrated to the new interfaces
- Added unit tests for `JournalSettingNg` entities, repository queries, and state providers.

### Changed
- Migrated codebase and Docker infrastructure to PHP 8.3, applying Rector transformations (constructor promotion, typed properties, return types, modern PHP 8.x syntax) and fixing PHPStan level-1 type errors.
- Moved deployment configurations to `deployment/ansible/` using Ansistrano, renamed the staging environment to `preprod`, and added deployment hooks for cache/Composer/Yarn tasks and php-fpm reload.
- Routed HTTPS via Traefik, shared database/Solr services with `episciences-infrastructure`, and cleaned up Apache SSL configuration.
- Updated project dependencies in `composer.lock`.

### Fixed
- [#1015](https://github.com/CCSDForge/episciences/issues/1015) / [RT#281920]: miscalculation of average times: Previously, when a statistics start date was set in the parameters, document versions prior to that date were not taken into account. As a result, the first submission date depended on this parameter, which could lead to inaccurate results for some documents. Now, if the first submission date is earlier than the statistics start date, the document is excluded.
- Fixed indentation of grouped and streamed handlers in production Monolog configuration.
- Fixed duplicate `ORM\Column` attribute in `UserAssignment` entity.
- Fixed variable resolution bug in `VolumeRepository::listQuery()` by replacing `$context` with `$filters`.
- Fixed variable mapping bug in `findOneByWithContext()` by mapping `$context` to `$context['isGranted']`.
- Fixed default `$appVersion` initialization in `Kernel` before include.
- Removed undefined class in `JournalSettingNgProvider`.

## v1.2.6 2026-04-24
### Fixed
- [RT#282494]: the number of reviews requested is incorrect.
- The range years for the evaluation statistics does include the period during witch no article was published.
### Changed
- SQl Query optimization

## v1.2.5 2026-04-09
### Added
- Docs: document testing and static analysis tools in README
- Unit tests
- ATOM feed endpoint alongside RSS
- [#129](https://github.com/CCSDForge/episciences-api/issues/129): Add the creation date and last update to the pages
### Changed
- Consideration of the section order when generating the Boards
- RSS 30 publications instead of 2
- Statistics rate calculations: 100% now refers to the total of accepted and declined articles
### Fixed
- Run composer install inside PHP 8.2 container in CI
- Detect Docker in coverage script for reliable report generation
- Bugs found during test
- Deprecation warnings for Symfony 7.3+, API Platform 3.3+, and related dependencies.
- RSS Incorrect Feed name
- RSS feed link generation using `Request::createFromGlobals()` to ensure correct scheme and host.

## v1.2.4 2026-02-04
### Changed
- Allow volume years to be a string
### Added
- related to [#106](https://github.com/CCSDForge/episciences-front/issues/106): "webmaster" and "copy editor" roles added to boards
- [#94](https://github.com/CCSDForge/episciences-front/issues/94): New labels for boards
### Fixed
- [#869](https://github.com/CCSDForge/episciences/issues/869#issue-3839027009): on the Editorial Board page, the sections are only partially displayed
- RT#267717: Volumes without published articles that were displayed even with
 the "do not display empty volumes (without published articles)" option enabled;
  the same applies to years and types
- Secondary volumes are not included in the list of volumes unless they are declared as primary volumes.
- [#100](https://github.com/CCSDForge/episciences-api/issues/100)
- The number of published articles returned by the collection of volumes included unpublished articles.
- The number of publications with one author is incorrect because the search is done by Surname or First name instead of First name and Surname.
- Wrong statistical indicator "Reviews received".
## v1.2.2 2025-03-18
### Changed
- Updated robots.txt rules
- Updated API Platform component and related project dependencies
- Updated the API documentation code

## v1.2.1 2025-01-09
### Changed
- Updated label for status 'reviewed' has been updated to 'reviewed pending editorial decision'
- Updated API Platform component and related project dependencies

## v1.2.0 2024-11-25
### Fixed
 - In some situations (COI enabled), the API return does not contain any private data
 - truncated uid identifier in hydra metadata "@id": uid identifier is now serialized
### Changed
- Return all volume's metadata on GET /volumes.
- Possibility of retrieving all accepted documents: /api/papers/?rvcode=rvcode&only_accepted=true
- "range" endpoints are no longer required: they have been merged with the "news" and "volumes" endpoints.
- Volumes: search by list of values [type].
- /api/boards: show only the following roles: 'editorial_board','scientific_board','former_member','technical_board','guest_editor','secretary','chief_editor' and 'editor'.
- automatic generation of the deployment tag
- JSON representation of document:
  - New class attribute Paper::document () ;
  - New query filter 'status' (/papers endpoint) ;
  - Do not expose duplicate informations available now in 'document' attribute
  - In offline mode, a document can be retrieved using either DocID or PaperID.
  - Do not include article's details when collecting all documents

### Added
- added robots.txt to disallow all bots
- Search endpoint: /api/search/
- Export endpoint: /api/papers/export/{docid}/{format}.
- /browse/authors/: Addition of a table of authors' 1st letters + addition of an element to the 'Others' table, which will contain everything that doesn't fit into [A-Z].
- Extensive research: GET /browse/authors?search=Bacc
- new endpoint "/browse/authors-search/{author_fullname}": author search by text.
- volumes & sections endpoints: returns the number of articles and the assigned editors.
- new query parameter for volumes and sections
- type range for volumes
- New attribute Volume::vol_number (volume number)
- Year range endpoints: Year filter is now dynamically build for News & volumes.
- New endpoint: /browse/authors/
- New Feed RSS endpoint.
- Set "pagination_maximum_items_per_page" to 1000 & "pagination_items_per_page" to 30.
- NEWS PAGE - Sorted by DESC date_creation
- Allow number of elements to be paginated client-side
- Volumes endpoint: add year & type filters
- News endpoint: add year filter.
- new field user's uuid
- Sections information to editorial Staff members
- New endpoints:
  1. Boards (/api/journals/boards/{code})
  2. Pages (/api/pages; /api/pages/{id})
  3. News (/api/news; /api/news/{id})

## v1.1.9 2024-04-19
### Fixed
- An extra character "s" is added to the "api/papers" endpoint.

## v1.1.8 2024-04-17
### Changed
- Upgrade from Symfony 6.4 to 7.0
- Adding sections End points for sections
- Adding Extra Data: statusLabel and repository
- refactoring + adding measurement's unit to publication delay indicators.
- if the journal's code is not recognized during authentication, an error 400 is returned.
- it is now possible to override the Cache and Log directories

## v1.1.7 2024-02-15
### Fixed
- related to the option to ignore statistics before a given date: not considered parameter: startAfterDate.

## v1.1.6 2024-02-14
### Fixed
- Improvements: related to the option to ignore statistics before a given date

## v1.1.5 2024-02-12
### Fixed
- not available "year" parameter in query.

## v1.1.4 2024-02-05
### Changed
- add an option to ignore statistics before a given date + improvements
- JWT Refresh Token: set 'single_use' param. to true: if refresh token is consumed, a new refresh token will be provided.

### Fixed
- Loss of roles when requesting a new token with a refresh token & new attribute User::currentJournalID & refactoring.
- Improvements: consuming a REST API endpoint: taking into account "conflicts of interest"

## v1.1.3 2024-02-01
### Fixed:
- [#11](https://github.com/CCSDForge/episciences-api/issues/11) Administrator do not have access to all journal's papers.

## v1.1.2 2024-01-31
### Changed
- Disabling the Pagination Client-side Globally:
  The pagination can now be enabled or disabled by adding a query parameter named pagination:
  GET /papers?pagination=false: disabled
  GET /papers?pagination=true: enabled
### Fixed:
- A new endpoint "api_login_check" for retrieving a JWT token is added in OpenAPI documentation:
  turn off API Platform compatibility (remove default JWT check_path in OpenAPI documentation) because a custom endpoint has been set up.

## v1.1.1 2024-01-17
### Changed
- Limit API Platform to v. 3.1.*

## v1.1 2023-11-24
### Changed
- New version for PHP 8.2 and updated dependencies

## v1.0.2 2023-04-06
### Fixed
- Stats: don't count duplicate users + update dependencies

## v1.0.1 2023-04-06
### Changed
- Stats limited to 2013
- Updates dependencies

## v1.0 2023-02-01
Updating 'Papers' entity:
- Renaming 'description' field
- Adding new field 'tag' (indicates whether the paper has been submitted or imported)
- Remove unused code
- Fixed: method 'fetchAllAssociative' not found in \Doctrine\DBAL\Statement.
- Avoid including imported articles in journal statistics.
