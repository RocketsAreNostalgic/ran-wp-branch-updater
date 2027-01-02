# Changelog

## [1.0.0-beta.26](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.25...v1.0.0-beta.26) (2027-01-01)


### Dependencies

* **archive:** adopt updater-support beta.24 custody ([#228](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/228)) ([7865cdb](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/7865cdba92cf7eac126cc03fde3e532930f7c0e5))

## [1.0.0-beta.25](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.24...v1.0.0-beta.25) (2026-12-27)


### Dependencies

* **support:** adopt updater-support beta.23 ([#217](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/217)) ([e163464](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/e1634648935ec071b80699f0b4325443b863ac9e))

## [1.0.0-beta.24](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.23...v1.0.0-beta.24) (2026-12-26)


### ⚠ BREAKING CHANGES

* **runtime:** harden WP custody, rollback, and deploy API ([#195](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/195))
* **api,runtime:** implement lean 1.0 contract ([#183](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/183))

### Features

* **lock:** expose lock-retention helpers for custom hosts ([#212](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/212)) ([f0295d4](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/f0295d4efbf3a943a6b06005d5c3d7e12df4d538))
* **runtime:** add plugin() and theme() runner entrypoints ([#189](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/189)) ([c6d3859](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/c6d3859d807059a19e2edc3e0dd090ca17405970))
* **runtime:** adopt shared updater lock and ZIP inspector ([#202](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/202)) ([81b1710](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/81b17106964cbb6a79884d40707e5ab38e51ea28))
* **runtime:** harden WP custody, rollback, and deploy API ([#195](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/195)) ([4c7f572](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/4c7f5725c1a6a32fac9ac8b9a946fbcee38ce78f))


### Bug Fixes

* **archive,runtime:** fix empty download and wrapped outcomes ([01e1946](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/01e19463b7a74bf807d6d680b0f95a46e2ece7a9)), closes [#186](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/186)
* **archive,runtime:** fix empty download and wrapped outcomes ([#187](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/187)) ([8cc19d0](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/8cc19d05a5119000de45765c011266b6f5628b6a))
* **archive:** enforce ZipArchive::CHECKCONS and document VCS install ([#201](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/201)) ([c065fcc](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/c065fcca79ebdfa901c408636b251cc116536c4d))
* harden subdirectory validation, ob cleanup, and semver ([#206](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/206)) ([929c396](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/929c39613e263b67a4e92c00b2b032f31c750bc6))
* **lock:** coordinate multisite auto_updater.lock on main site ([#197](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/197)) ([48a520a](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/48a520afd1652381789c460cdb40bebb25331d24))
* **parity:** adopt updater-support beta.22 and align checks ([#211](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/211)) ([64c3b36](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/64c3b36299120b15fe795ba6060dfa368d10320e))
* **runtime:** adopt updater-support beta.21 and harden deploys ([645f255](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/645f255f15ecf1767b009651b618410516634637)), closes [#203](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/203)
* **runtime:** preserve wrapped reason under reason-less host outcome ([66af65e](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/66af65e29c52e36971aca0cce4a06bdbc54ab9bd)), closes [#186](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/186)
* **runtime:** tighten install guard, ref, roots, and staging ([#192](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/192)) ([b0922fc](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/b0922fc305210743d4908d471c4d711910397d97))
* **wordpress:** harden install hooks, skin, and source check ([#210](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/210)) ([24845a3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/24845a37a00c0e05366f9ecbc803189932ef0091))
* **wordpress:** reject no-op upgrades and foreign completions ([#214](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/214)) ([b156017](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/b156017fac36578fb6da38e6660826406cf11ca3))


### Code Refactoring

* **api,runtime:** implement lean 1.0 contract ([#183](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/183)) ([db26997](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/db2699759d1676f7e47815911168a41365b48045))

## [1.0.0-beta.23](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.22...v1.0.0-beta.23) (2026-12-19)


### ⚠ BREAKING CHANGES

* **api:** drop primary_outcome and expose version details ([#181](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/181))
* **runtime:** preflight themes, direct deploy, download stage ([#179](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/179))
* **runtime:** type archive failures, stale locks, update ids ([#178](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/178))
* **composer:** use rocketsarenostalgic/wp-branch-updater ([#176](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/176))

### Features

* **composer:** use rocketsarenostalgic/wp-branch-updater ([#176](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/176)) ([195984e](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/195984e88199b059a140ddcbb7605a9b7d57b0e9))
* **runtime:** preflight themes, direct deploy, download stage ([#179](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/179)) ([7f7ab2b](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/7f7ab2b2052571cd2b4fa9f03de12936defa4218))


### Bug Fixes

* **runtime:** type archive failures, stale locks, update ids ([#178](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/178)) ([d98d4cb](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/d98d4cb6b92a6c71a6242156025a28955209828c))


### Code Refactoring

* **api:** drop primary_outcome and expose version details ([#181](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/181)) ([d390fa9](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/d390fa93c2799e2d4c53f969d809728e84db2238))

## [1.0.0-beta.22](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.21...v1.0.0-beta.22) (2026-12-11)


### Bug Fixes

* harden error propagation, staging custody and lock tokens ([#164](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/164)) ([c629856](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/c629856ecd4524d4ebd52534dbdf061498e1d0e2))

## [1.0.0-beta.21](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.20...v1.0.0-beta.21) (2026-12-09)


### Bug Fixes

* **archive:** report opposite package type in validator ([#158](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/158)) ([78af7ac](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/78af7ac7d0e5574dba6c894ec13e8c23eb57c6b1))
* **wordpress:** support chrooted WP_Filesystem paths in executor ([#161](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/161)) ([5faa027](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/5faa0277c88c13c98e48d09612bafc65266b3af0))

## [1.0.0-beta.20](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.19...v1.0.0-beta.20) (2026-11-24)


### Bug Fixes

* **runner:** preserve outcomes and classify escaping failures ([#151](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/151)) ([8dc217a](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/8dc217ad5d6f1870994bc1c2e5852e014ce67b4e))

## [1.0.0-beta.19](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.18...v1.0.0-beta.19) (2026-11-24)


### Features

* **runner:** allow commit rollbacks and retire standalone ([#144](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/144)) ([c8201c9](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/c8201c9d5816fe2a06a41573d7c0aecc794d6305))


### Bug Fixes

* align archive bounds and move head check outside lock ([f338fc2](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/f338fc2257f7bb8d127bdda607fefa9599c496c9)), closes [#148](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/148) [#149](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/149)
* align archive bounds and move head check outside lock ([#150](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/150)) ([a3a03a2](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/a3a03a28a842a80425dd3ec7df2113bd4be38ce5))
* **archive:** fix version, header, path and custody checks ([#145](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/145)) ([79eda8c](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/79eda8c9d374c5f511f5262e2426e4e2a5321ab2))
* harden archive staging, validation bounds, and journal ([#137](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/137)) ([ccaeca4](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/ccaeca4676da4558ad09064d597d97e01f0d0220))
* retain zero-inode ownership across partial archive writes ([8d90b21](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/8d90b21db8e8dcdf3f9de2636871abf01e3e441e)), closes [#148](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/148)
* **runner:** use the locked branch deployment baseline ([#138](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/138)) ([d3a9262](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/d3a9262d871045531936a1dbe01d9c24629eb462))
* **wordpress:** fix source selection, result checks and locks ([#141](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/141)) ([b4afdc3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/b4afdc3aa7717630e9c01d125ed3f8e4c2886b21))


### Dependencies

* **support:** adopt updater-support beta.11 shared helpers ([#147](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/147)) ([5817e71](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/5817e71c5ccee62093281d1559652673eb3c36c7))

## [1.0.0-beta.18](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.17...v1.0.0-beta.18) (2026-11-20)


### Bug Fixes

* **runtime:** treat case-only folder names as one target ([#131](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/131)) ([6115083](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/61150836c1d823f39817b1b14102a37fc093a658))

## [1.0.0-beta.17](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.16...v1.0.0-beta.17) (2026-11-17)


### ⚠ BREAKING CHANGES

* **runtime:** replace RAN\WPBranchUpdater\V1\Archive\PackageSubdirectory imports with RAN\UpdaterSupport\V1\PackageDirectory. The admitted API remains version 4.

### Bug Fixes

* **runtime:** admit mixed-case folders with shared directory rules ([#128](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/128)) ([4bd52ab](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/4bd52ab89bc2cce4a1a85a56309aa2cc3c5d427f))

## [1.0.0-beta.16](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.15...v1.0.0-beta.16) (2026-11-16)


### ⚠ BREAKING CHANGES

* **runner:** refuse to overwrite a version-control working copy ([#125](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/125))

### Features

* **runner:** refuse to overwrite a version-control working copy ([#125](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/125)) ([ec4cd1b](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/ec4cd1ba3322963ea8a450e688ce7edf203914b6))

## [1.0.0-beta.15](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.14...v1.0.0-beta.15) (2026-11-13)


### Features

* **errors:** add failure reasons and screened detail ([#122](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/122)) ([9289fbe](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/9289fbea6f65f063469039d272e3989ce2805cd1))

## [1.0.0-beta.14](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.13...v1.0.0-beta.14) (2026-11-03)


### Performance

* reject declared aggregate overflow before entry streams ([#104](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/104)) ([95dd974](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/95dd974f080395e3908ca0dc7960e28faa758196))

## [1.0.0-beta.13](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.12...v1.0.0-beta.13) (2026-10-29)


### Bug Fixes

* accept WordPress-compatible archive and child-theme headers ([#103](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/103)) ([1790fac](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/1790facbf3a7ff7be28e0ed96794fc017e7bf270))
* reject integer-coercible file journal attempt IDs ([#102](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/102)) ([378c152](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/378c1520ba960dfbdc39b28b1bc27e83ebcdb004))

## [1.0.0-beta.12](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.11...v1.0.0-beta.12) (2026-10-16)


### Features

* validate explicit initial package identity (admitted API 3) ([#95](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/95)) ([fcfbbad](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/fcfbbad9ec2458f80fba57ce2fc09672645f1501))

## [1.0.0-beta.11](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.10...v1.0.0-beta.11) (2026-10-16)


### Features

* add non-reclaiming updater lock acquisition ([#92](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/92)) ([c8ea438](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/c8ea438df0d5e54d6ecf33bb6bd4fae9c3b7e77e))
* verify explicitly selected historical commits ([#93](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/93)) ([386555f](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/386555fa6a4313c569f62e631b220b75e1df53d5))

## [1.0.0-beta.10](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.9...v1.0.0-beta.10) (2026-10-14)


### ⚠ BREAKING CHANGES

* simplify archive ownership and preflight observations ([#89](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/89))

### Code Refactoring

* simplify archive ownership and preflight observations ([#89](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/89)) ([a578ebf](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/a578ebf4bf5f599e32b7f762cf5cbb73abb985c4))

## [1.0.0-beta.9](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.8...v1.0.0-beta.9) (2026-10-08)


### Bug Fixes

* validate WordPress boundaries and enforce PHPStan level 8 ([#83](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/83)) ([3dee4e0](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/3dee4e0b8842e9ce08d281d6125e1edef8cb3508))

## [1.0.0-beta.8](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.7...v1.0.0-beta.8) (2026-10-01)


### ⚠ BREAKING CHANGES

* complete connected Branch snake_case API ([#72](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/72))
* use snake_case bootstrap named arguments ([#70](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/70))
* migrate package-local owned names to snake_case ([#68](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/68))

### Code Refactoring

* complete connected Branch snake_case API ([#72](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/72)) ([e2238f3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/e2238f3b5b999a810f7f573613813ce65042ed2a))
* migrate package-local owned names to snake_case ([#68](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/68)) ([7ff885d](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/7ff885dca4dc569c48981370350217c963f8870e))
* use snake_case bootstrap named arguments ([#70](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/70)) ([7ffa651](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/7ffa651aa195b5fad84ab91c1890931b6622bcd2))

## [1.0.0-beta.7](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.6...v1.0.0-beta.7) (2026-09-27)


### ⚠ BREAKING CHANGES

* use snake_case for admitted attempt journals ([#64](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/64))

### Code Refactoring

* use snake_case for admitted attempt journals ([#64](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/64)) ([01cdc29](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/01cdc293eddb6a2e75324901ee7408e7b76579c8))

## [1.0.0-beta.6](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.5...v1.0.0-beta.6) (2026-09-23)


### ⚠ BREAKING CHANGES

* adopt Support snake_case archive API ([#61](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/61))

### Code Refactoring

* adopt Support snake_case archive API ([#61](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/61)) ([8b5079d](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/8b5079dee019f188354408a38e08e0b7e51b0c2c))

## [1.0.0-beta.5](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.4...v1.0.0-beta.5) (2026-09-15)


### Bug Fixes

* **release:** enforce squash release classification ([#51](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/51)) ([967e92b](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/967e92b5eb5b5858eb8aa0e724dcaf97292fcd49))

## [1.0.0-beta.4](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.3...v1.0.0-beta.4) (2026-09-14)


### Bug Fixes

* **release:** recognize production dependency changes ([#43](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/43)) ([e4e9af3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/e4e9af33b449740d5f513aaf5760e7f04dc2cf7f))


### Dependencies

* pin updater-support 0.1.0-beta.2 ([#42](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/42)) ([d68b9d3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/d68b9d337cb23284a4f3ec5216b172bee413f2be))

## [1.0.0-beta.3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.2...v1.0.0-beta.3) (2026-09-14)


### Features

* expose validated expanded archive bytes ([#37](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/37)) ([89da8d3](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/89da8d311df577b80686d618c5b9aaaa99ef5470))

## [1.0.0-beta.2](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v1.0.0-beta.1...v1.0.0-beta.2) (2026-09-12)


### Bug Fixes

* add delayed release recovery ([5a54220](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/5a54220454d158fdebc06ebc873409eb0b6fddbd))
* align artifact limit validation with release API ([8ffc107](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/8ffc10788de0d6ad3977d6ff1f183e26c53f39a4))
* align branch artifact limit contract ([0209fb7](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/0209fb7189c7b519600364856d38a412a54f7ce2))
* align provider artifact limit input ([7627146](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/76271469a941d33245c24390d0c08e4d0ab3463e))
* allow bounded branch archive limits ([a2290dc](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/a2290dc7cb386076be0828d2c56f33ae41a04974))
* allow hosts to configure maximum artifact bytes ([866eb12](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/866eb12492f3a9d89f53c2ba4f9ffb72a5a9d0aa))
* bound provider archive acquisition ([756e890](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/756e890a11f043f8d172e3d921bc59edd8352968))
* configure standalone artifact limit ([76e287c](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/76e287c16a786af6e850a9e7ef90c0af46050434))
* expose standalone artifact limit ([2524a8e](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/2524a8ed39d044a89e448c329c4f9b9a8e9cdada))
* pass artifact limit to provider acquisition ([33cdef0](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/33cdef01186306f011a6a5b40eca26afd52cfd0e))
* pass recovery GitHub request boundary ([de9bd97](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/de9bd97efb931a048a0da90a94b333e147d6c96c))
* reject historical release successor conflicts ([610c515](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/610c515278392d8779bd0345625908455c9d666e))
* retain partial label recovery ([d96db43](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/d96db432f66937bef734c993e63d2ecf49f12d5d))
* support release publisher beta version bumps ([dec8167](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/dec8167925f08e7ab9280d6276d9d7fa805627c2))
* support release publisher beta version bumps ([ac22f50](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/ac22f50ab06193f7c14b0dca3a56ac0381798a0e))
* thread configured archive limit through provider source ([fa007af](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/fa007af346bdca004555f8ca15bdd9f51009ad52))

## [1.0.0-beta.1](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/compare/v0.1.0-beta.1...v1.0.0-beta.1) (2026-09-10)


### ⚠ BREAKING CHANGES

* normalise branch updater public vocabulary
* adopt WPBranchUpdater V1 namespace

### Code Refactoring

* adopt WPBranchUpdater V1 namespace ([02ee944](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/02ee94485fdaaf0cd107dbaec31d6af9a302367a))
* normalise branch updater public vocabulary ([2bd27da](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/2bd27daa5de5a0c247159bfd8ab444b484f2db75))

## 0.1.0-beta.1 (2026-09-09)

### Features

* extract provider-neutral WordPress branch deployment ([93923c4](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/93923c48520d76360e59ff2f754407d1992f497a))

### Bug Fixes

* use branch deployment package source error code ([48347ab](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/48347ab9ba5e35fcba0900b6eef41098879fff6b))
* validate persisted journal state invariants ([4816a6b](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/commit/4816a6b6484c012c81d06c1feb47dcb6ee0907c1))

## [Unreleased]

All notable changes to this package are documented here.
