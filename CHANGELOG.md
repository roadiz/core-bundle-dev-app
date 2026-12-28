# Changelog

All notable changes to Roadiz will be documented in this file.

## [2.7.72](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.71...v2.7.72) - 2026-12-28

### Bug Fixes

- **(documents)** give up images killing the worker - ([81e41b7](https://github.com/roadiz/core-bundle-dev-app/commit/81e41b7d87c1f59febf39744633ace99d48e2f14))
- **(node)** stop duplicating universal documents - ([25e6974](https://github.com/roadiz/core-bundle-dev-app/commit/25e69745aa3c50601bc3ac52266bcf96a6eaa9bc))

### Documentation

- add upgrade notes for 2.7.72 - ([e8f2fa7](https://github.com/roadiz/core-bundle-dev-app/commit/e8f2fa784f427084daa6daa10616056312879311))


## [2.7.71](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.70...v2.7.71) - 2026-12-25

### Bug Fixes

- **(core)** prevent data loss and endless retries - ([cd4eef0](https://github.com/roadiz/core-bundle-dev-app/commit/cd4eef030d9f9bd2d56b791a381500cc1b434cac))
- **(core)** apply publication dates and own credentials - ([44b3761](https://github.com/roadiz/core-bundle-dev-app/commit/44b3761ed2c31c23d92a663e23bb0717d44fc356))
- **(core)** harden files, webhooks and workers - ([f1c2e84](https://github.com/roadiz/core-bundle-dev-app/commit/f1c2e848e288ca5f4d983ad4fa9668ea68b959e6))
- **(documents)** cap sizes, drop private thumbnails - ([1e84b07](https://github.com/roadiz/core-bundle-dev-app/commit/1e84b0795f7c5e57374e594c66d9888bc0bcde6c))
- **(documents)** keep thumbnails used elsewhere - ([603d7e9](https://github.com/roadiz/core-bundle-dev-app/commit/603d7e9edcac6face3d5ed52a37f6167330b960d))
- **(rozier)** cache asset manifest per version - ([ea03d99](https://github.com/roadiz/core-bundle-dev-app/commit/ea03d99e1e5da5b1e4626cd8552ffe40a4d7bd12))


## [2.7.70](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.69...v2.7.70) - 2026-12-22

### Bug Fixes

- **(rozier)** show messages as plain text - ([41105d2](https://github.com/roadiz/core-bundle-dev-app/commit/41105d27cef8f339c7e4120aaa922a82e700c946))


## [2.7.69](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.68...v2.7.69) - 2026-12-20

### Bug Fixes

- **(core)** harden Markdown, usages and list sorts - ([606f234](https://github.com/roadiz/core-bundle-dev-app/commit/606f2340c3f334a3d1f23cb91cbe5e05da6960f6))


## [2.7.68](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.67...v2.7.68) - 2026-12-19

### Bug Fixes

- **(rozier)** alignment ratio, duplicate button - ([4ed95d5](https://github.com/roadiz/core-bundle-dev-app/commit/4ed95d5d35924477972fc42e8914f9155673d172))


## [2.7.67](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.66...v2.7.67) - 2026-12-19

### Bug Fixes

- document replace and custom form fields - ([02bd589](https://github.com/roadiz/core-bundle-dev-app/commit/02bd5892576b8e46a3a03316e497b41faab6e6d5))


## [2.7.66](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.65...v2.7.66) - 2026-12-17

### Bug Fixes

- **(generator)** no API filters on hidden fields - ([98cc628](https://github.com/roadiz/core-bundle-dev-app/commit/98cc628f9c955c6f61ef2d0fbe1ec05d95b04f7c))
- **(realm)** purge pages of bulk-written realm nodes - ([591a3df](https://github.com/roadiz/core-bundle-dev-app/commit/591a3dfb2a5afc2db403297cb171f967f3729c63))
- **(realm)** handle cycles, re-adds and PostgreSQL - ([9280fd2](https://github.com/roadiz/core-bundle-dev-app/commit/9280fd2c6e0bc3efe821426fa7fc7202ebdf06ca))
- **(realm)** apply realms on every read path - ([d047504](https://github.com/roadiz/core-bundle-dev-app/commit/d047504f4623083f4dc834686eb8b1129174013a))
- **(realm)** write inherited realm nodes on save - ([9b4c004](https://github.com/roadiz/core-bundle-dev-app/commit/9b4c0045dab709423cf23884e24015b1bd5205ab))
- **(realm)** keep realm re-joined before its clean - ([5edcfbd](https://github.com/roadiz/core-bundle-dev-app/commit/5edcfbd260d668b0715e958e96e11584cb460fc6))


## [2.7.65](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.64...v2.7.65) - 2026-12-15

### Bug Fixes

- **(solr)** skip realm fields, reindex ancestors - ([df3fcbd](https://github.com/roadiz/core-bundle-dev-app/commit/df3fcbd5f353a3baf88ed04b55bd0ba2c5fd0d01))


## [2.7.64](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.63...v2.7.64) - 2026-12-14

### Bug Fixes

- **(solr)** filter realms in search results - ([0442edf](https://github.com/roadiz/core-bundle-dev-app/commit/0442edf360603c2eb1288f1390ab80c329b047c3))


## [2.7.63](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.62...v2.7.63) - 2026-12-06

### Bug Fixes

- check access to newly attached documents - ([56e7840](https://github.com/roadiz/core-bundle-dev-app/commit/56e7840c074efef504a47710d02432d06088705c))
- keep trashed node references and chroots - ([42e3462](https://github.com/roadiz/core-bundle-dev-app/commit/42e346299f50c76fdeca06a5c6a6a13660110568))


## [2.7.62](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.61...v2.7.62) - 2026-12-05

### Bug Fixes

- **(core)** invalidate realm cache on realm changes - ([518d259](https://github.com/roadiz/core-bundle-dev-app/commit/518d25936a729fbcc54c89368594f70495a1c380))
- **(core)** reset settings and decorators per request - ([7c65c30](https://github.com/roadiz/core-bundle-dev-app/commit/7c65c30764ffd9741eb33510617b7f25db4f53d8))
- **(core)** reset document URL generator state - ([0e5a8f0](https://github.com/roadiz/core-bundle-dev-app/commit/0e5a8f0cde149aa5e782c875587b0092118f4fd4))
- **(core)** build JWT users from their own payload - ([e6fe993](https://github.com/roadiz/core-bundle-dev-app/commit/e6fe993d0dd09c18efc073dbcbcb2d9ec4f53b02))
- **(core)** resolve loggable user at flush time - ([699cbab](https://github.com/roadiz/core-bundle-dev-app/commit/699cbabbea9d2c3b4cabebbea07040269a98862c))
- **(core)** reset status flags between requests - ([fc2499f](https://github.com/roadiz/core-bundle-dev-app/commit/fc2499f29b433619d1c6819047b746ce6dc15d2b))
- **(rozier)** reset controller state between requests - ([019b952](https://github.com/roadiz/core-bundle-dev-app/commit/019b95255622a98477956f04df0cc70e28812332))
- **(solr)** reset search handler options - ([d89684b](https://github.com/roadiz/core-bundle-dev-app/commit/d89684b358c449c9af6d599d1e45d27bdb6d819f))

### Documentation

- add long-running worker upgrade notes - ([3b4879d](https://github.com/roadiz/core-bundle-dev-app/commit/3b4879db3cc4efed4be1cbf35e9f443df9c03221))

## [2.7.61](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.60...v2.7.61) - 2026-12-03

### Features

- **(core)** allow editing own chroot content ([#628](https://github.com/roadiz/core-bundle-dev-app/issues/628)) - ([ebc1024](https://github.com/roadiz/core-bundle-dev-app/commit/ebc1024b7f02fe2a114ec7fd3f01c05827788a58))

## [2.7.60](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.59...v2.7.60) - 2026-12-01

### Bug Fixes

- **(rozier)** record last login of OpenID users - ([600d532](https://github.com/roadiz/core-bundle-dev-app/commit/600d5324ca21b5c7bd0a650d431c9cccf976935b))

## [2.7.59](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.58...v2.7.59) - 2026-11-30

### Bug Fixes

- **(documents)** keep shared custom form documents - ([1299641](https://github.com/roadiz/core-bundle-dev-app/commit/1299641775075d37e0ba62043deecafa0c2188c4))
- **(documents)** add private derivatives command - ([f14f1a0](https://github.com/roadiz/core-bundle-dev-app/commit/f14f1a0e96daafa32bbe988f8c3889c44e1c788e))
- **(realm)** keep realms still given by a root - ([29b457d](https://github.com/roadiz/core-bundle-dev-app/commit/29b457dcc33230a82b901c5320d336ac608cf199))
- **(realm)** enforce DENY realms on Twig front - ([2663a40](https://github.com/roadiz/core-bundle-dev-app/commit/2663a403ca6454503dc48316c07116a2606a5218))
- **(rozier)** harden back-office access rules - ([e6a0430](https://github.com/roadiz/core-bundle-dev-app/commit/e6a04304811d95fa26df08435877cee7ba57fbe8))
- **(users)** notify old address on email change - ([94d6983](https://github.com/roadiz/core-bundle-dev-app/commit/94d69834b2d510512887ec99336f7d84f808b721))
- **(users)** restrict chrooted email edition - ([8c5de2c](https://github.com/roadiz/core-bundle-dev-app/commit/8c5de2c01636da69f55aecc8ca2354b968b7d8d0))
- harden realms, attachments, served files - ([18bb3ba](https://github.com/roadiz/core-bundle-dev-app/commit/18bb3ba18c3c64c86d54e6eab1c6c4bdab020233))
- harden exports, cache headers and login - ([b85ee10](https://github.com/roadiz/core-bundle-dev-app/commit/b85ee10b7bc7ef9e2b56138e2975d4b4a211fce4))

### Testing

- skip media thumbnails without tools ([#623](https://github.com/roadiz/core-bundle-dev-app/issues/623)) - ([e4b498f](https://github.com/roadiz/core-bundle-dev-app/commit/e4b498f17e3a94463c0e6e7d797e6f888fa8cb4d))

## [2.7.58](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.57...v2.7.58) - 2026-11-30

### Bug Fixes

- **(documents)** gate and log privacy changes - ([facb69b](https://github.com/roadiz/core-bundle-dev-app/commit/facb69becf8231c2b95d8f7c666ce7cb77ef1211))
- **(documents)** sandbox active types on download - ([f17b1be](https://github.com/roadiz/core-bundle-dev-app/commit/f17b1beef3530da879941c220277e6db903f5913))
- **(documents)** restrict custom form attachments - ([868149d](https://github.com/roadiz/core-bundle-dev-app/commit/868149d9ec46295d0a3b9907839147cf2a7a8221))
- **(node)** keep realms, check parent on duplicate - ([ebdebb6](https://github.com/roadiz/core-bundle-dev-app/commit/ebdebb6a9290c2ec37e472cf02c4b150a215b3b5))
- **(nodes)** enforce node status and move rules - ([275c84f](https://github.com/roadiz/core-bundle-dev-app/commit/275c84f6518630538640c6788469846d7178e1d5))
- **(realm)** skip realm filters on system reads - ([a0edf84](https://github.com/roadiz/core-bundle-dev-app/commit/a0edf8473970d862e6d569412267bb5975522231))
- **(realm)** resolve realm-gated home page as 401 - ([619a84a](https://github.com/roadiz/core-bundle-dev-app/commit/619a84a1bc82ce1e463b6dedd616a6758e403298))
- **(realm)** hide denied blocks in references - ([5344460](https://github.com/roadiz/core-bundle-dev-app/commit/5344460fffd8f9d0080a8cf1fb5454de8745976d))
- **(rozier)** scope node tree and explorer to chroot - ([7ea90d0](https://github.com/roadiz/core-bundle-dev-app/commit/7ea90d0d109579e4b0b7e973c53f06549074a14a))
- **(users)** lock new users into creator's chroot - ([ec00116](https://github.com/roadiz/core-bundle-dev-app/commit/ec00116ed1393014ee50c1cd2657e43a60546347))

## [2.7.57](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.56...v2.7.57) - 2026-11-29

### Bug Fixes

- **(api)** filter realm-gated nodes and private documents - ([867c143](https://github.com/roadiz/core-bundle-dev-app/commit/867c1436e861035b22caecae04e385feb0807b53))
- **(api)** scope preview of chrooted JWTs to chroot - ([9560183](https://github.com/roadiz/core-bundle-dev-app/commit/95601832993f77e7fee8618b01c34eca892def16))
- **(api)** check target user on user item reads - ([ebf14db](https://github.com/roadiz/core-bundle-dev-app/commit/ebf14dbbd4601b8d46b3406cae6e707e85d257ce))
- **(api)** stop serving GraphQL - ([6a1748f](https://github.com/roadiz/core-bundle-dev-app/commit/6a1748f178ad996ef4fc7803c9f37b6f4ea32d34))
- **(core-bundle)** send purges with raw HTTP client - ([150233c](https://github.com/roadiz/core-bundle-dev-app/commit/150233c8e567b337b4490a32cd0eb013b9c765f3))
- **(custom-form)** guard generic webhook HTTP client - ([64dae63](https://github.com/roadiz/core-bundle-dev-app/commit/64dae63a6904447069426705904ff5fa0e2ab6fb))
- **(documents)** keep file extension on rename - ([a69d27e](https://github.com/roadiz/core-bundle-dev-app/commit/a69d27e843f31d78fa63d6a5e95e0ce245bbe886))
- **(documents)** check extensions on stored file names - ([290b7fa](https://github.com/roadiz/core-bundle-dev-app/commit/290b7fa17dbbf99e643d5e903bf4b18689e71e40))
- **(realm)** refine realm resolver caching - ([2339be1](https://github.com/roadiz/core-bundle-dev-app/commit/2339be1e73b4588a55beaf16701382c629a5b9fd))
- **(rozier)** require custom forms role to export answers - ([0ce747d](https://github.com/roadiz/core-bundle-dev-app/commit/0ce747dbd6f09a8b2fab89b67839802b31da7122))
- **(rozier)** only import roles held by the user - ([e99c10b](https://github.com/roadiz/core-bundle-dev-app/commit/e99c10bdf908990110db823bf9e64d6feff9bc14))
- **(rozier)** check node access in search and bulk tag - ([2112b8f](https://github.com/roadiz/core-bundle-dev-app/commit/2112b8fc19f3f2851b143686e47004343157f58b))
- **(rozier)** match node sub-resources with their node - ([a3f3f59](https://github.com/roadiz/core-bundle-dev-app/commit/a3f3f5999a068173b080888c52a0b6338f5411c0))
- **(security)** enforce per-item admin access - ([d9a6466](https://github.com/roadiz/core-bundle-dev-app/commit/d9a64662ba56ae668e9c1defe225eb5f5821742c))

## [2.7.56](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.55...v2.7.56) - 2026-11-16

### Bug Fixes

- **(rozier)** add explorer_provider block for display explorer fields errors enxt to their field - ([7ebefc0](https://github.com/roadiz/core-bundle-dev-app/commit/7ebefc0fb6684ad217c7e14c91dc9b81346bfbf5))

## [2.7.55](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.54...v2.7.55) - 2026-11-09

### Bug Fixes

- **(rozier)** authorize destination when moving a node - ([6aee869](https://github.com/roadiz/core-bundle-dev-app/commit/6aee869fbe0793674da33e571bb49882b093f17e))

## [2.7.54](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.53...v2.7.54) - 2026-10-29

### Bug Fixes

- **(serializer)** translate DTO thumbnail fields ([#547](https://github.com/roadiz/core-bundle-dev-app/issues/547)) - ([6f6f4d8](https://github.com/roadiz/core-bundle-dev-app/commit/6f6f4d8955ec5c4264b5dee383049397fdec5a44))

## [2.7.53](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.52...v2.7.53) - 2026-10-27

### Bug Fixes

- **(solr)** index only title of realm-protected nodes ([#522](https://github.com/roadiz/core-bundle-dev-app/issues/522)) - ([92541b6](https://github.com/roadiz/core-bundle-dev-app/commit/92541b6188845d94790ad2ad06c51a4ed1750689))

## [2.7.52](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.51...v2.7.52) - 2026-10-20

### Bug Fixes

- **(serializer)** add altSources to DocumentDto ([#516](https://github.com/roadiz/core-bundle-dev-app/issues/516)) - ([9f795f3](https://github.com/roadiz/core-bundle-dev-app/commit/9f795f3ad63cd3315126866314c2342d54d7e6e2))

### Performance

- **(api)** prefetch tree-walker media and refs ([#514](https://github.com/roadiz/core-bundle-dev-app/issues/514)) - ([d5ebb17](https://github.com/roadiz/core-bundle-dev-app/commit/d5ebb1702022c31161a239704c8b0b614375379e))

## [2.7.51](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.50...v2.7.51) - 2026-10-17

### Bug Fixes

- **(api)** stable JSON-LD type and ids for walkers ([#508](https://github.com/roadiz/core-bundle-dev-app/issues/508)) - ([ba6f67a](https://github.com/roadiz/core-bundle-dev-app/commit/ba6f67ae7189e07771464dd5e8c1b98d8a46e722))
- **(serializer)** keep path normalizer uncacheable - ([d82860d](https://github.com/roadiz/core-bundle-dev-app/commit/d82860d4bbf1f015bd16095913eacbb376189996))

### CI/CD

- create GitHub release from changelog ([#510](https://github.com/roadiz/core-bundle-dev-app/issues/510)) - ([dd1cf98](https://github.com/roadiz/core-bundle-dev-app/commit/dd1cf98f467cdf51244db19ef311d5f5aa8e5798))

### Performance

- **(node-types)** compile definitions in cache dir ([#509](https://github.com/roadiz/core-bundle-dev-app/issues/509)) - ([39048b0](https://github.com/roadiz/core-bundle-dev-app/commit/39048b0788189afdaa43aadaeb577cdf2e81aa45))
- **(serializer)** replace item decorators with enrichers - ([f361992](https://github.com/roadiz/core-bundle-dev-app/commit/f3619928417b5176ab98fbaa92ecae2d337edc06))

### Testing

- **(serializer)** make snapshots timezone-independent - ([c62fe9c](https://github.com/roadiz/core-bundle-dev-app/commit/c62fe9c9210b9e2b9311bc9c00de9d13adc366a2))
- **(two-factor)** avoid TOTP code expiring mid-test - ([194650f](https://github.com/roadiz/core-bundle-dev-app/commit/194650f043d6078053b31c5554c4112758e56ae8))

## [2.7.50](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.49...v2.7.50) - 2026-10-16

### Bug Fixes

- **(security)** never output unsanitized SVG ([#503](https://github.com/roadiz/core-bundle-dev-app/issues/503)) - ([26a2a45](https://github.com/roadiz/core-bundle-dev-app/commit/26a2a4597fcc1a090c7a640b76179c1c6adcf3d0))
- **(solr)** support standalone cores in solr:init ([#498](https://github.com/roadiz/core-bundle-dev-app/issues/498)) - ([5789caf](https://github.com/roadiz/core-bundle-dev-app/commit/5789caf0ff98ec13cfbae1a87206d613a2ecefa4))

## [2.7.49](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.48...v2.7.49) - 2026-10-14

### Bug Fixes

- **(preview)** restore ROLE_BACKEND_USER default role - ([e3728f4](https://github.com/roadiz/core-bundle-dev-app/commit/e3728f402dc057c488f86511c84187f1fe7e6060))
- improve deprecated error and info message - ([3def138](https://github.com/roadiz/core-bundle-dev-app/commit/3def1382964446b74ffa72ad6d0125c7f837227a))

## [2.7.47](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.46...v2.7.47) - 2026-10-09

### Bug Fixes

- update deps - ([283a045](https://github.com/roadiz/core-bundle-dev-app/commit/283a045f7e2f91d4361e6019d63f8c574a8fdfd0))

### Documentation

- **(custom_forms)** update allowed mime types for document fields ([#474](https://github.com/roadiz/core-bundle-dev-app/issues/474)) - ([dc066b9](https://github.com/roadiz/core-bundle-dev-app/commit/dc066b9bdd9f49cfe05ecacc2c2bfb2aaeeadbac))

### Features

- **(api)** add new ROLE_ACCESS_LIVE_PREVIEW and split ROLE_ACCESS_PREVIEW to ROLE_BACKEND_USER - ([0ecc8c2](https://github.com/roadiz/core-bundle-dev-app/commit/0ecc8c2b4ebdc50a2a0c9b100724595af70b9243))

## [2.7.46](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.45...v2.7.46) - 2026-09-29

### Features

- **(zoho)** improve webhookProvider with cache and for duplicate data - ([90611d7](https://github.com/roadiz/core-bundle-dev-app/commit/90611d74229235d496956e83a8bb1b3bf1d52dc1))

## [2.7.45](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.44...v2.7.45) - 2026-09-28

### Bug Fixes

- **(users)** require current password on own change ([#491](https://github.com/roadiz/core-bundle-dev-app/issues/491)) - ([79cd6df](https://github.com/roadiz/core-bundle-dev-app/commit/79cd6dfc3b8f57f20cd30e844a2b59de4dd3845e))

### Features

- **(api)** add fallback character quota ([#483](https://github.com/roadiz/core-bundle-dev-app/issues/483)) - ([276183f](https://github.com/roadiz/core-bundle-dev-app/commit/276183fbe775526432a32eee6ced695079ef994f))
- **(rozier)** add headless live preview column ([#490](https://github.com/roadiz/core-bundle-dev-app/issues/490)) - ([2ae5826](https://github.com/roadiz/core-bundle-dev-app/commit/2ae5826b8550fc213be7bf15662e53cfcc970d60))

## [2.7.44](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.43...v2.7.44) - 2026-09-11

### Bug Fixes

- **(solr)** relax mm when analysis drops words ([#479](https://github.com/roadiz/core-bundle-dev-app/issues/479)) - ([e34b8f9](https://github.com/roadiz/core-bundle-dev-app/commit/e34b8f98078938b4b5de4c068732fdfee632f9ac))

## [2.7.43](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.42...v2.7.43) - 2026-09-11

### ⚠ Breaking changes

- Switched to edismax query filter by default,
AbstractSearchHandler has new methods

### Bug Fixes

- **(Rozier)** handle ajax response error with getResponseErrorMessage util ([#472](https://github.com/roadiz/core-bundle-dev-app/issues/472)) - ([8b89d8f](https://github.com/roadiz/core-bundle-dev-app/commit/8b89d8f848b1505e32d03248da6d2817bb229454))
- **(realm)** skip DENY filter for back-end users ([#478](https://github.com/roadiz/core-bundle-dev-app/issues/478)) - ([59528a1](https://github.com/roadiz/core-bundle-dev-app/commit/59528a153c97476b958b929473c4d6e238eead6d))
- **(solr)** [**breaking**] restore Lucene phrase query for multi-word search ([#475](https://github.com/roadiz/core-bundle-dev-app/issues/475)) - ([4c056fb](https://github.com/roadiz/core-bundle-dev-app/commit/4c056fbb0dc6bb23f34136d44bde1bdb90e13f68))

### Features

- **(documents)** prefer YouTube maxresdefault cover ([#473](https://github.com/roadiz/core-bundle-dev-app/issues/473)) - ([0c77c7f](https://github.com/roadiz/core-bundle-dev-app/commit/0c77c7f363c0207a4b5bcf7ca4a84e57ea3d3fc4))
- machine translation automation on node-tree ([#471](https://github.com/roadiz/core-bundle-dev-app/issues/471)) - ([601fb87](https://github.com/roadiz/core-bundle-dev-app/commit/601fb87bfc11a309005d535c09f76c02e5a71484))

## [2.7.42](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.41...v2.7.42) - 2026-08-28

### Features

- **(captcha)** add self-hosted Cap provider - ([a405429](https://github.com/roadiz/core-bundle-dev-app/commit/a405429db77a0edcc20105fa8e49f67a643bc3ef))

## [2.7.41](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.40...v2.7.41) - 2026-08-28

### Bug Fixes

- **(migrations)** switch MySQLPlatform to AbstractMySQLPlatform to support latest MariaDB driver - ([bfaca99](https://github.com/roadiz/core-bundle-dev-app/commit/bfaca99333fbea20785408f73fc79fb4d7ccede2))

### Documentation

- add upgrade notice to register LimeniusLiformBundle bundle in projects - ([2316c82](https://github.com/roadiz/core-bundle-dev-app/commit/2316c8216ddd422ec2ef81737961d2bd929b1114))

## [2.7.40](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.39...v2.7.40) - 2026-08-28

### Documentation

- uniformize packages README - ([be39a5a](https://github.com/roadiz/core-bundle-dev-app/commit/be39a5aee524a9b31e4c203eba98287ba0378d00))

## [2.7.39](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.38...v2.7.39) - 2026-08-28

### Bug Fixes

- **(forms)** replace rezozero/liform-bundle with official limenius/liform-bundle and injecting missing features - ([7a8d2f5](https://github.com/roadiz/core-bundle-dev-app/commit/7a8d2f574111207be1eb2babb42cdac2fdef57c1))
- use null coalescing assignement operator when possible - ([a20c58f](https://github.com/roadiz/core-bundle-dev-app/commit/a20c58f6bc66ce20c2dceb994762c61168a77fef))

### Documentation

- improve UPGRADE.md - ([1246926](https://github.com/roadiz/core-bundle-dev-app/commit/12469263dc36df46d10612a271570522ed5fbfbc))
- aligned copilot instructions - ([428ea38](https://github.com/roadiz/core-bundle-dev-app/commit/428ea3807ecafb2c43099c708f42d7bbf856025f))
- align AGENTS.md - ([d5e3145](https://github.com/roadiz/core-bundle-dev-app/commit/d5e3145c918d6aac207ba7782a6e74065fb47a0e))
- update LICENSE year - ([bc55f8e](https://github.com/roadiz/core-bundle-dev-app/commit/bc55f8e39444ca287eaf0dfd881620c8f714b3b5))

### Testing

- add LiformInterface regression test - ([2ff8a26](https://github.com/roadiz/core-bundle-dev-app/commit/2ff8a2600fff26c01a4c147833c5c5490b2cfdef))
- remove packages github actions for consistency with monorepo - ([3d22c91](https://github.com/roadiz/core-bundle-dev-app/commit/3d22c91de11f3c0b2be1e7a41ddb8965473f1922))

## [2.7.38](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.37...v2.7.38) - 2026-08-24

### Bug Fixes

- **(captcha)** do not require captcha header if service is disabled/not configured - ([bbb723a](https://github.com/roadiz/core-bundle-dev-app/commit/bbb723a1c1e1b5d5f735bc4808a6400755c7aaba))
- **(core-bundle)** enforce realm DENY on direct node reads - ([54ef2d5](https://github.com/roadiz/core-bundle-dev-app/commit/54ef2d5de763fa966c0aa5dcfc7a631f5e42142f))
- **(core-bundle)** bind login links to password and require POST confirmation - ([3e3d534](https://github.com/roadiz/core-bundle-dev-app/commit/3e3d534dd46c029d8eaecdcb745fa21ffbd5b0b9))
- **(core-bundle)** dispatch admin password-reset email asynchronously - ([f007fcd](https://github.com/roadiz/core-bundle-dev-app/commit/f007fcdc8ef2d9f480ce8fbe369ffd34104cc5c4))
- **(core-bundle)** block webhook SSRF and enforce NotFilter allowlist - ([b28fe83](https://github.com/roadiz/core-bundle-dev-app/commit/b28fe83abc54f039d4c6d552b52dbaa83286650f))
- **(documents)** display real upload error messages, not [object Object] - ([f26f10a](https://github.com/roadiz/core-bundle-dev-app/commit/f26f10a9d468374f33b11d439c191bb8a2caeead))
- **(documents)** send the upload CSRF token as form data, not a header - ([bc5bb56](https://github.com/roadiz/core-bundle-dev-app/commit/bc5bb5684429c7ab4afeb454849fbfddcfa7abc1))
- **(documents)** cap feed fetch size and fix Apple Podcast id check - ([4b3c3b2](https://github.com/roadiz/core-bundle-dev-app/commit/4b3c3b29657407baf1948fa265d007b8e425bc6e))
- **(documents)** reject forbidden file extensions on upload - ([1a60aee](https://github.com/roadiz/core-bundle-dev-app/commit/1a60aee84f5516028717f17e1e0c0ee6e6c85ade))
- **(open-id)** verify id_token signature and email_verified claim - ([5c281bb](https://github.com/roadiz/core-bundle-dev-app/commit/5c281bb29615b48b7c7c5e6d529f7bddc60fb3dc))
- **(rozier-bundle)** rate-limit admin login flows - ([fcd0aad](https://github.com/roadiz/core-bundle-dev-app/commit/fcd0aad8b554ce26ad61fc9ca406298c37275f11))
- **(tests)** fail loudly on DB errors instead of silently skipping - ([7edd3c5](https://github.com/roadiz/core-bundle-dev-app/commit/7edd3c519c755c5af120eda09d111f3443a4e27a))
- **(two-factor-bundle)** require 2FA code at API token issuance - ([4aaa2f7](https://github.com/roadiz/core-bundle-dev-app/commit/4aaa2f74e97594fe40b17b0a01052ff836f84beb))
- **(two-factor-bundle)** stronger backup codes and throttle 2fa check - ([7570c40](https://github.com/roadiz/core-bundle-dev-app/commit/7570c40c60c3258e29ef5767f09eab1ab0993fd2))
- **(user-bundle)** do not reveal existing accounts on signup - ([27ec111](https://github.com/roadiz/core-bundle-dev-app/commit/27ec111010162f8b9b3991e5ffe9c24e179fea91))
- **(user-bundle)** rate-limit per-email and async the reset email - ([1135ce7](https://github.com/roadiz/core-bundle-dev-app/commit/1135ce7e8439ce09030ec03626cde985ba8d2712))
- validate main_color at the source instead of escaping per sink - ([19899b1](https://github.com/roadiz/core-bundle-dev-app/commit/19899b1c28d1d714b6d8a86f277bc1196a4fcafb))
- escape custom-form color and anchor hex color regex - ([6f231e4](https://github.com/roadiz/core-bundle-dev-app/commit/6f231e42758032df51f41a2d7a47f3e2920ae620))
- escape main_color output and drop script from iframe allowlist - ([b1c7ad9](https://github.com/roadiz/core-bundle-dev-app/commit/b1c7ad9a9ffd2c17a6ef1613c22d99b178229930))

### CI/CD

- stub Rozier admin asset manifest before running phpunit - ([e42c2b1](https://github.com/roadiz/core-bundle-dev-app/commit/e42c2b1df9d570c8689bb67d8a15527937fcd28b))
- flush Doctrine 2nd-level cache between DB engine passes - ([78851bb](https://github.com/roadiz/core-bundle-dev-app/commit/78851bb5f18a86434bdb0ad059570430256bf5f2))
- provision database, redis, mailer and varnish for tests - ([81a1805](https://github.com/roadiz/core-bundle-dev-app/commit/81a1805e860268103b87d86d13b78d7185acb72e))

### Documentation

- document remaining security-audit fixes in UPGRADE.md - ([340fb0c](https://github.com/roadiz/core-bundle-dev-app/commit/340fb0c7ddc838cfbcd7f3f95e0779ed3c28aed0))
- note asset manifest caching after pnpm build - ([e8923c3](https://github.com/roadiz/core-bundle-dev-app/commit/e8923c35c3ccd1eacf4540d8911ebc937b9950eb))
- document security-audit hardening in UPGRADE.md - ([0bd4418](https://github.com/roadiz/core-bundle-dev-app/commit/0bd4418cd76a5d13c7f849fae406d2c04bd884b7))
- update LLMs instructions - ([ca23fe7](https://github.com/roadiz/core-bundle-dev-app/commit/ca23fe74f23727dbed48f3f6536d44be604f65e8))

### Features

- **(core-bundle)** sign outbound webhook payloads with HMAC - ([7e16eb3](https://github.com/roadiz/core-bundle-dev-app/commit/7e16eb365b1f6546fdcd0d710f363c2517e24e00))

### Refactor

- **(user-bundle)** reuse core-bundle password-reset-link message - ([adb2445](https://github.com/roadiz/core-bundle-dev-app/commit/adb244577c2e4985035de6cfc1a573d23ddbc72f))

### Styling

- fix php-cs-fixer ordering in LoginRequestAsyncEmailTest - ([c158832](https://github.com/roadiz/core-bundle-dev-app/commit/c1588325e65798575087af21f23ab512ce651615))

### Testing

- **(core-bundle)** confirm custom-form POST is captcha-protected - ([e96c695](https://github.com/roadiz/core-bundle-dev-app/commit/e96c6955917ec360d0a0ca4267e80e34ed6e2654))
- **(core-bundle)** cover authorization voters and realm query filtering - ([982a90b](https://github.com/roadiz/core-bundle-dev-app/commit/982a90b9fd440ba5be35a93d071f1108f51a0751))
- **(jwt)** cover HostedDomain and UserInfoEndpoint constraints - ([fcb96f0](https://github.com/roadiz/core-bundle-dev-app/commit/fcb96f000fe7d19ae020d70c20c9529f8eca507b))
- **(openid)** pin id_token validation constraint assembly - ([0952c80](https://github.com/roadiz/core-bundle-dev-app/commit/0952c80ce595a8b63bb5010bf6503c4567d67fca))
- **(random)** cover token generator length, charset and uniqueness - ([9ff90d4](https://github.com/roadiz/core-bundle-dev-app/commit/9ff90d45ee2a7036ecdb7e58002f20201b4f7ab4))
- **(two-factor-bundle)** cover 2FA skip-branch and backup codes - ([bae1ce9](https://github.com/roadiz/core-bundle-dev-app/commit/bae1ce9208d2f7d452b687bc16e066c76c54318a))
- **(user-bundle)** cover password reset, request and email validation - ([88de71e](https://github.com/roadiz/core-bundle-dev-app/commit/88de71e5954b79ca7c16d132190c4694ce632e47))
- silence api-platform alwaysBootKernel deprecation, surface real error on CI page-render failures - ([9a7d1ba](https://github.com/roadiz/core-bundle-dev-app/commit/9a7d1bae75589e01686837022e7cc2d670265a06))
- register test suites for 4 previously unwired bundles - ([dba4629](https://github.com/roadiz/core-bundle-dev-app/commit/dba46293e168795da9f80ff2aa12af51fcdfbfe9))

## [2.7.37](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.36...v2.7.37) - 2026-08-16

### Bug Fixes

- **(security)** pin remote fetches to validated IP ([#465](https://github.com/roadiz/core-bundle-dev-app/issues/465)) - ([bbdabb4](https://github.com/roadiz/core-bundle-dev-app/commit/bbdabb418ec26841892ea76817128219becb04bd))
- address direct deprecation notices - ([9b489e0](https://github.com/roadiz/core-bundle-dev-app/commit/9b489e091561e2b3d7009edda1fca07dfb9b019a))

## [2.7.36](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.35...v2.7.36) - 2026-07-31

### Features

- **(solr)** add tags on solr filter-query and facet-query ([#464](https://github.com/roadiz/core-bundle-dev-app/issues/464)) - ([708920a](https://github.com/roadiz/core-bundle-dev-app/commit/708920ac66119ce43dcfe7a25bf16d931afaf8a5))

## [2.7.35](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.34...v2.7.35) - 2026-07-21

### Bug Fixes

- **(command)** reimplemented `nodes:force-universal` CLI command - ([bf284e1](https://github.com/roadiz/core-bundle-dev-app/commit/bf284e11297e959a273f2acc58ee106da570b87b))
- **(folders)** fixed missing folder color in FolderExplorerItem.php - ([49d8bac](https://github.com/roadiz/core-bundle-dev-app/commit/49d8bac33a21120edcafb1b71372d488fce50180))
- **(repositories)** fixed duplicated FolderRepository::countSearchBy which did not call applyFilterByCriteria - ([bd5e3f1](https://github.com/roadiz/core-bundle-dev-app/commit/bd5e3f1f071738e6bbe8e26f18562ebc3b4869df))

## [2.7.34](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.33...v2.7.34) - 2026-07-08

### Features

- **(seo)** add declarative shareImage node-type field - ([860de92](https://github.com/roadiz/core-bundle-dev-app/commit/860de923bb22bbe23871c4e824286d1bd57c49a0))

## [2.7.33](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.32...v2.7.33) - 2026-07-08

### Bug Fixes

- **(nodes)** use decorated node-type display name ([#461](https://github.com/roadiz/core-bundle-dev-app/issues/461)) - ([9a35080](https://github.com/roadiz/core-bundle-dev-app/commit/9a35080cd7db18e213e81e8df0c0c2afdbebf6fa))

### Features

- **(seo)** replace title-duplicating meta-description fallback with an explicit node-type field ([#460](https://github.com/roadiz/core-bundle-dev-app/issues/460)) - ([0ac40e0](https://github.com/roadiz/core-bundle-dev-app/commit/0ac40e020f211eaf8eb80c40d78ce04165b10198))

## [2.7.32](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.31...v2.7.32) - 2026-07-03

### Features

- **(documents)** add getPublicUri to media finders - ([0ad306e](https://github.com/roadiz/core-bundle-dev-app/commit/0ad306e9016fe7515dfd62af538b3f720a1f17db))

## [2.7.31](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.30...v2.7.31) - 2026-07-01

### Bug Fixes

- **(Rozier)** downgrade cropperjs ([#453](https://github.com/roadiz/core-bundle-dev-app/issues/453)) - ([ec41dae](https://github.com/roadiz/core-bundle-dev-app/commit/ec41dae6597066a1450c03a8a8bfdfe75e1d8aa2))
- update compose env with profiles ([#456](https://github.com/roadiz/core-bundle-dev-app/issues/456)) - ([735399e](https://github.com/roadiz/core-bundle-dev-app/commit/735399ebefb22443b2b1e69f38bfc8bdf4891c74))

### Features

- **(solr)** default node source search to exclude embargoed content and added facets support ([#455](https://github.com/roadiz/core-bundle-dev-app/issues/455)) - ([3253c24](https://github.com/roadiz/core-bundle-dev-app/commit/3253c2421e073499f4180fdc93de5f4bc60d00fb))

## [2.7.29](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.28...v2.7.29) - 2026-06-29

### Bug Fixes

- **(markdown editor)** auto focus with URL anchor - ([dcfd09f](https://github.com/roadiz/core-bundle-dev-app/commit/dcfd09f8e3f735f92d83d0da24a5a908a1f421ed))

## [2.7.28](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.27...v2.7.28) - 2026-06-10

### Bug Fixes

- ensure RealmNode::$node and RealmNode::$realm properties are not null or set - ([a355fa3](https://github.com/roadiz/core-bundle-dev-app/commit/a355fa35b4d82030f88602002a511a0f34ea3365))

## [2.7.27](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.26...v2.7.27) - 2026-06-10

### Features

- add new CompactTagPurger to reduce Cache-Tags header size with very large API responses with lots of resources. - ([64a8457](https://github.com/roadiz/core-bundle-dev-app/commit/64a84570df0efabbcd823ee8964fcf551adf5bc0))

## [2.7.26](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.25...v2.7.26) - 2026-05-29

### Bug Fixes

- **(Search)** resolve DQL error when sorting NodesSources by Node fields - ([e743cd2](https://github.com/roadiz/core-bundle-dev-app/commit/e743cd29a16893035cf1bd24fb80d7bb30309d17))
- use Lazyload AJAX navigation for document edit links in modals - ([e6844a6](https://github.com/roadiz/core-bundle-dev-app/commit/e6844a6f144e0fea1d471d16a4588c95814bd83a))
- fix DocumentPreviewListItem.vue edit button behaviour for non-images documents. - ([c0bbca0](https://github.com/roadiz/core-bundle-dev-app/commit/c0bbca082ac314ef24cecf86a2f2992d2749d94d))

### CI/CD

- align GitHub Actions workflows across all sub-packages - ([0c00a9b](https://github.com/roadiz/core-bundle-dev-app/commit/0c00a9b24c72bb2e66889eb384079ddb40f985bf))

## [2.7.25](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.24...v2.7.25) - 2026-05-27

### Bug Fixes

- **(Form)** guard against null and non-array value in JoinDataTransformer - ([0d6de48](https://github.com/roadiz/core-bundle-dev-app/commit/0d6de482d0d035c7b1ad9cb120710cd3e2d42bea))

## [2.7.24](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.23...v2.7.24) - 2026-05-27

### Bug Fixes

- **(Document)** missing xlsm mime-type mapping - ([62a353d](https://github.com/roadiz/core-bundle-dev-app/commit/62a353d976d2d67e77c13c598aefcbb6c5826bd7))
- **(Form)** cast joined entities ID to string before searching them in array - ([37667cf](https://github.com/roadiz/core-bundle-dev-app/commit/37667cfb651a136c117f126243a83d7d2afd5bad))

## [2.7.23](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.22...v2.7.23) - 2026-05-26

### Bug Fixes

- **(search)** never add fuzzy suffix on highlighting - ([52d609d](https://github.com/roadiz/core-bundle-dev-app/commit/52d609d105d2d45c52bade92dd4d8f26a4d28ebd))
- **(search)** extract Solr boost values as named constants and widen fuzzify method visibility ([#431](https://github.com/roadiz/core-bundle-dev-app/issues/431)) - ([1e1c4df](https://github.com/roadiz/core-bundle-dev-app/commit/1e1c4df39cbd86af4893119a49218e853548df8c))

## [2.7.22](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.21...v2.7.22) - 2026-05-20

### Features

- **(document)** add filesize and copyright dates to DocumentDto - ([dbd4391](https://github.com/roadiz/core-bundle-dev-app/commit/dbd4391bdb356e7bdb780f49d4b383166d80dce9))

## [2.7.21](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.20...v2.7.21) - 2026-05-18

### Bug Fixes

- **(walker)** stop recursing into reachable children in AutoChildrenNodeSourceWalker - ([70320ac](https://github.com/roadiz/core-bundle-dev-app/commit/70320ac5ef1974e6ef54397f8be8e01e304d5c61))

## [2.7.20](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.19...v2.7.20) - 2026-04-29

### Features

- **(solr)** add fuzzy search configuration options ([#408](https://github.com/roadiz/core-bundle-dev-app/issues/408)) - ([35d31d2](https://github.com/roadiz/core-bundle-dev-app/commit/35d31d2e0e2a2360b14f3ef76ecacb98431beb12))
- **(solr)** add fuzzy search configuration options - ([66685fc](https://github.com/roadiz/core-bundle-dev-app/commit/66685fcad030ac04d11b55ed732d16ecfaca9d37))

## [2.7.19](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.18...v2.7.19) - 2026-04-29

### Bug Fixes

- **(EntityGenerator)** apply normalizationContext on proxied many-to-many getters - ([136187e](https://github.com/roadiz/core-bundle-dev-app/commit/136187ed29dd1a4428992c8b044c48bf77d36e9a))
- phpstan - ([ddb00bb](https://github.com/roadiz/core-bundle-dev-app/commit/ddb00bb203b3b30912a805ff88fabf3276b7f027))
- use width and height for document adjust - ([9c260f2](https://github.com/roadiz/core-bundle-dev-app/commit/9c260f28e6dbded597889c6664da2a19e6e1d1b2))

## [2.7.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.17...v2.7.18) - 2026-04-20

### Bug Fixes

- **(OpenID)** generate and validate OpenID Connect nonce - ([28035ed](https://github.com/roadiz/core-bundle-dev-app/commit/28035ed6706823fcad015cf8ffecf783205993f6))
- **(tests)** improve assertions in ArticleTest - ([5c95700](https://github.com/roadiz/core-bundle-dev-app/commit/5c95700feaf672674898cb4633529f5a13a9bda3))

## [2.7.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.16...v2.7.17) - 2026-04-20

### Bug Fixes

- refactor flysystem local adapter definition creation - ([03af5a3](https://github.com/roadiz/core-bundle-dev-app/commit/03af5a302da035752c58ddaa5d8bb0cc1ee5e241))

## [2.7.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.15...v2.7.16) - 2026-04-15

### Bug Fixes

- **(rozier)** use function-based exclude in postcss-pxtorem to prevent px-to-rem conversion in Less files - ([c2ec937](https://github.com/roadiz/core-bundle-dev-app/commit/c2ec9372e2b7c3cc7d457f901ce3a3010273cfad))

## [2.7.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.14...v2.7.15) - 2026-04-15

### Bug Fixes

- **(rozier)** update newParentId assignment logic to avoid sending "null" or "undefined" query-string ([#421](https://github.com/roadiz/core-bundle-dev-app/issues/421)) - ([0eef181](https://github.com/roadiz/core-bundle-dev-app/commit/0eef1810470ba34420791a8ac90b3df36b8441ec))

## [2.7.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.13...v2.7.14) - 2026-04-10

### Bug Fixes

- remove unnecessary null coalescing and limit PHPStan parallel workers - ([d8f968b](https://github.com/roadiz/core-bundle-dev-app/commit/d8f968bd489c819e9971b6e22da4726f95fc784a))

## [2.7.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.12...v2.7.13) - 2026-04-08

### Bug Fixes

- **(api)** return empty array instead of null in WebResponseTrait::getBlocks() - ([477168f](https://github.com/roadiz/core-bundle-dev-app/commit/477168f85d8b9d774605e657db8638d8ca74ca69))

## [2.7.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.11...v2.7.12) - 2026-03-29

### Bug Fixes

- **(rozier)** implement ResetInterface on RozierServiceRegistry ([#418](https://github.com/roadiz/core-bundle-dev-app/issues/418)) - ([e85e4fb](https://github.com/roadiz/core-bundle-dev-app/commit/e85e4fbfd575c33b6a7aa1c2a9cd486566a394a0))

## [2.7.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.10...v2.7.11) - 2026-03-25

### Features

- add new podEduc embed finder - ([4f56a0b](https://github.com/roadiz/core-bundle-dev-app/commit/4f56a0b579c92bf7615d411e291d7af939345d7c))

## [2.7.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.9...v2.7.10) - 2026-03-22

### Bug Fixes

- **(security)** strip raw HTML in markdown filters by default, add opt-in allowHtml flag - ([a202c7e](https://github.com/roadiz/core-bundle-dev-app/commit/a202c7ef4d790cfc19d8cd6afd4b9317d715fdb1))
- **(security)** disable external entity resolution in SvgSizeResolver - ([aee511d](https://github.com/roadiz/core-bundle-dev-app/commit/aee511d5849c34d1f038bb2f8bb2bbd66b8b2ad7))
- **(security)** gate stack trace in JSON 403 responses behind kernel.debug - ([3d43817](https://github.com/roadiz/core-bundle-dev-app/commit/3d43817098b149344ec55efa7c625864f31e65b4))
- **(security)** replace Mersenne Twister functions with CSPRNG in PasswordGenerator - ([09304f2](https://github.com/roadiz/core-bundle-dev-app/commit/09304f22a1a38bf81f1f4f5387c4c28747234581))
- **(security)** verify OAuth2 state CSRF token on OpenID callback - ([408d67d](https://github.com/roadiz/core-bundle-dev-app/commit/408d67d171eb45c89bab01ed743aa6eec099d70e))
- **(security)** hash Realm passwords and prevent plaintext exposure - ([98db951](https://github.com/roadiz/core-bundle-dev-app/commit/98db951f1bce4f13721925712e790095fff64db6))

### Documentation

- add Realm documentation - ([655a9f7](https://github.com/roadiz/core-bundle-dev-app/commit/655a9f7e303d19f4688660aae0914e9456610ad7))

## [2.7.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.8...v2.7.9) - 2026-03-19

### Bug Fixes

- **(security)** reject unsafe remote URLs in DownloadedFile::fromUrl method - GHSA-rc55-58f4-687g - ([7904f69](https://github.com/roadiz/core-bundle-dev-app/commit/7904f690a51b88b1c72c02149ebdf85fa81f19f2))

## [2.7.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.7...v2.7.8) - 2026-03-19

### Bug Fixes

- **(translations)** add original attribute to translation files - ([94f9ade](https://github.com/roadiz/core-bundle-dev-app/commit/94f9ade529f6f317be1d6c36542daa9d90c4723f))

## [2.7.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.6...v2.7.7) - 2026-03-19

### Bug Fixes

- update default login image URL - ([59af59a](https://github.com/roadiz/core-bundle-dev-app/commit/59af59a5f0e940daace67524dc12797001a935e6))

## [2.7.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.5...v2.7.6) - 2026-03-19

### Bug Fixes

- **(cache)** update cache clearing logic for Doctrine ORM - ([5a84790](https://github.com/roadiz/core-bundle-dev-app/commit/5a847908d6449680139d054f5a999f7377ec9114))
- **(controller)** return response directly instead of sending it - ([4e10d44](https://github.com/roadiz/core-bundle-dev-app/commit/4e10d44858cb1a72cb280aef17ee5d0b9e7d0234))
- **(docker)** use PHP 8.3 for development to align with minimum requirement - ([e3d1242](https://github.com/roadiz/core-bundle-dev-app/commit/e3d12423cc6db6fd9a09f53b3b74f4a4ea83ae55))
- **(fixtures)** add groups.json import fixture - ([1681127](https://github.com/roadiz/core-bundle-dev-app/commit/1681127418f807a748d5ef44332e84c553f76e67))
- do not use double backslashes on DotEnv variables - ([dade9f3](https://github.com/roadiz/core-bundle-dev-app/commit/dade9f3343f988b4cd30a411148a021f17e718bb))

### Testing

- improve article web response test logic - ([a95074b](https://github.com/roadiz/core-bundle-dev-app/commit/a95074bc7dc1e04884ed55d127cc973f43c81bdd))

## [2.7.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.4...v2.7.5) - 2026-03-03

### Bug Fixes

- rector - ([4af9c47](https://github.com/roadiz/core-bundle-dev-app/commit/4af9c47311081c24db6b626b135abaf31f316974))

## [2.7.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.3...v2.7.4) - 2026-03-03

### Bug Fixes

- add attribute indexes for webhook fields in CustomForm - ([8176369](https://github.com/roadiz/core-bundle-dev-app/commit/8176369d3188b459d2c4f6d91814cae3de8a7e98))

## [2.7.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.2...v2.7.3) - 2026-02-26

### Bug Fixes

- remove phpoffice/phpspreadsheet and fix rector - ([0836bc9](https://github.com/roadiz/core-bundle-dev-app/commit/0836bc94e8cc2ec20f71540de58994868b8393f0))

## [2.7.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.1...v2.7.2) - 2026-02-23

### Bug Fixes

- add priority to login reset confirmation route - ([a6bfc27](https://github.com/roadiz/core-bundle-dev-app/commit/a6bfc27429fa2cf04074471ed8469cc138da27a1))

## [2.7.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.0...v2.7.1) - 2026-02-03

### Bug Fixes

- **(deps)** update rezozero/tree-walker to v1.7.0 - ([8a7f1e1](https://github.com/roadiz/core-bundle-dev-app/commit/8a7f1e17add9c16b12cb682a7c687e3204963521))
- **(serializer)** add ApiResource attribute to multiple classes and Dto - ([3249936](https://github.com/roadiz/core-bundle-dev-app/commit/3249936f037cf7b0969f6dea9189cc297077e2ec))
- **(serializer)** add NodesSourcesTypeNormalizer to enforce `@type` correct normalization - ([5188961](https://github.com/roadiz/core-bundle-dev-app/commit/51889616038de321b9a1d50ca21aad8f48098c01))

## [2.7.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.26...v2.7.0) - 2026-01-25

### ⚠ Breaking changes

- Upgrade Symfony dependencies to version 7.4.*, remove obsolete roadiz/font-bundle ([#327](https://github.com/roadiz/core-bundle-dev-app/issues/327))

### Bug Fixes

- **(auth)** do not log user login if token is JWTPostAuthenticationToken - ([20c2793](https://github.com/roadiz/core-bundle-dev-app/commit/20c2793e202e54ffd6ac6d0df40bb98f9afd417a))
- update return type annotation for getValueType - ([8b58a79](https://github.com/roadiz/core-bundle-dev-app/commit/8b58a79cb5a81c08368357f7f758d871832e4126))

### Documentation

- **(extensions)** add entity thumbnail documentation and configuration - ([23b07c0](https://github.com/roadiz/core-bundle-dev-app/commit/23b07c0f352c47a9cb8c7337701b6dd07bfa90d7))
- **(translate)** Translate Assistant for automatic Markdown translation - ([576618f](https://github.com/roadiz/core-bundle-dev-app/commit/576618fda1ceab19d3f0d52b984a2fe7d99f5dd7))
- correct punctuation and formatting in documentation - ([3803b3b](https://github.com/roadiz/core-bundle-dev-app/commit/3803b3b04a7c805cdbd5efe31fb25ba40c238b67))
- update agent guidelines and upgrade notes - ([e823571](https://github.com/roadiz/core-bundle-dev-app/commit/e8235718b6ba2981ec910e699f4c82f6b7364839))
- add documentation for optional Roadiz bundles ([#329](https://github.com/roadiz/core-bundle-dev-app/issues/329)) - ([4600c4a](https://github.com/roadiz/core-bundle-dev-app/commit/4600c4ae7ddfd3446f7eb7eec5e6a77c24720cd7))

### Features

- **(nodes_sources)** add isPublished method for serialization - ([5572359](https://github.com/roadiz/core-bundle-dev-app/commit/5572359f53f9945df07d6eac6bde023f6c8131b2))
- Add webhook system for CustomForms to dispatch data to external CRM systems ([#308](https://github.com/roadiz/core-bundle-dev-app/issues/308)) - ([37e5702](https://github.com/roadiz/core-bundle-dev-app/commit/37e5702cf6f736b6fcf5929b1fea807d1c829376))
-  [**breaking**]upgrade Symfony dependencies to version 7.4.*, remove obsolete roadiz/font-bundle ([#327](https://github.com/roadiz/core-bundle-dev-app/issues/327)) - ([70eff97](https://github.com/roadiz/core-bundle-dev-app/commit/70eff974d0e6632656a1d4159203c14ded2bd18e))

### Refactor

- **(security)** move role hierarchy to separate file - ([bcf4216](https://github.com/roadiz/core-bundle-dev-app/commit/bcf4216e4af08aca168804fb3f8560f84d002439))

### Styling

- **(meta-icon)** update favicon sizes and types - ([a8a5a1f](https://github.com/roadiz/core-bundle-dev-app/commit/a8a5a1ff99dd0999156e0609fcfbdde602568d5b))

## [2.6.26](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.25...v2.6.26) - 2025-11-21

### Bug Fixes

- **(cache)** fixed autowire syntax for cache clearer - ([cf7fd1f](https://github.com/roadiz/core-bundle-dev-app/commit/cf7fd1fd1f084179134f36f14d26954ae5c72f3a))

### Features

- **(ui)** add rz-dashboard, row and panel css components - ([462023f](https://github.com/roadiz/core-bundle-dev-app/commit/462023f78b17a267ced4b20981021257cd6393b0))

## [2.6.25](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.24...v2.6.25) - 2025-11-20

### Bug Fixes

- **(documents)** Update realIdPattern to capture query strings - ([fbb302a](https://github.com/roadiz/core-bundle-dev-app/commit/fbb302aaf702bd9a6f3b81ecab854e1a23626b10))
- **(impersonation)** url encode username in admin link - ([dcd9221](https://github.com/roadiz/core-bundle-dev-app/commit/dcd92212652dc4868ab431c0ab4e7f7c710e6839))
- **(migrations)** Fixed missing DB indexes drop in existing migrations - ([669f65d](https://github.com/roadiz/core-bundle-dev-app/commit/669f65ddf69f8e508dab36717ab78bc1905dc07e))
- **(ui)** prevent duplicate webp source in DrawerItem - ([7056fe2](https://github.com/roadiz/core-bundle-dev-app/commit/7056fe29ea6049b63ca478ba7acb6f2519c2d3f2))
- update condition for normalizing document explorer_thumbnail - ([913fdb6](https://github.com/roadiz/core-bundle-dev-app/commit/913fdb6abc727cc5488372bcd0c935c71f67c2d0))

### Features

- **(User)** add UserUsernameChangedEvent and dispatch on username change - ([c994f4e](https://github.com/roadiz/core-bundle-dev-app/commit/c994f4ef36cb6bd34728048427b8a50cf78fa595))
- **(routes)** migrate tags YAML routes to and add new routes attribute - ([c496e01](https://github.com/roadiz/core-bundle-dev-app/commit/c496e012838b047d56c2c4a78d3df11e07101ca6))
- **(routes)** migrate ajax YAML routes to and add new routes attribute - ([c1fb7a1](https://github.com/roadiz/core-bundle-dev-app/commit/c1fb7a186c0d9a61f5e73b8edaf899d732017f86))
- **(routes)** migrate YAML routes to and add new routes attribute - ([ec3ffda](https://github.com/roadiz/core-bundle-dev-app/commit/ec3ffdabffe32802c74197fe190e0cea2b8c172f))
- **(ui)** update dashboard layout to make it extendable - ([aeb6901](https://github.com/roadiz/core-bundle-dev-app/commit/aeb690178cd58d232de39e85a0689b562ff79753))
- add node copy and paste feature ([#303](https://github.com/roadiz/core-bundle-dev-app/issues/303)) - ([9be1242](https://github.com/roadiz/core-bundle-dev-app/commit/9be124239a04ff160691db548e4a1c7c27367308))
- replace hard-coded public and preview nodes-sources URL with proxy redirection - ([76c0d61](https://github.com/roadiz/core-bundle-dev-app/commit/76c0d610a1c5f9e71f889fd9e6be3e1c554dd511))
- add message / form field / fieldset components - ([b8d251f](https://github.com/roadiz/core-bundle-dev-app/commit/b8d251fe1e02c56cedb2c2bff897a428433cee49))
- setup fieldset style and stories - ([82678ba](https://github.com/roadiz/core-bundle-dev-app/commit/82678ba0b410bafb09ff8da7a5ec67bec5a388b2))
- add rzMessage and RzFormField - ([7855a4c](https://github.com/roadiz/core-bundle-dev-app/commit/7855a4c6d45b6bdf596f6742a57d7ce50b43f2fb))

### Refactor

- **(rzMessage)** add style for message text - ([4331214](https://github.com/roadiz/core-bundle-dev-app/commit/4331214892c7fb089ba2fd32812c54fb192b81d6))
- update message under form field - ([1050ebf](https://github.com/roadiz/core-bundle-dev-app/commit/1050ebf46b495844933419210a7fbc045fe7d49d))
- use different method to style fieldset - ([0112bdb](https://github.com/roadiz/core-bundle-dev-app/commit/0112bdb246f8b2c9b11da3ab6674ca7659d91121))
- fix css var prefix name - ([3e3c5ef](https://github.com/roadiz/core-bundle-dev-app/commit/3e3c5ef460e3f1b97fff550f880fb4d4eeb56fed))
- update and import renderer method - ([26710e2](https://github.com/roadiz/core-bundle-dev-app/commit/26710e2a005039112389876ca753c218ff67eb62))
- update style and use renderer DOM methoods - ([c454144](https://github.com/roadiz/core-bundle-dev-app/commit/c45414453ccc90239267ae7138441a382c097c81))

### Styling

- **(ui)** replace border-radius with clip-path for node images - ([227ed42](https://github.com/roadiz/core-bundle-dev-app/commit/227ed4214944b3605511c3e9299913061990ad7f))
- simplify element inside fieldset and update style - ([b31e126](https://github.com/roadiz/core-bundle-dev-app/commit/b31e1267cedbbf891bb465535129233dabebb3bc))

## [2.6.24](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.23...v2.6.24) - 2025-10-31

### Bug Fixes

- **(routes)** update role requirements to include digits - ([e26ba12](https://github.com/roadiz/core-bundle-dev-app/commit/e26ba12314180eeac2eb768eca31168047fa0ba2))

### CI/CD

- **(deptrac)** add Deptrac to ensure packages and bundles coupling ([#275](https://github.com/roadiz/core-bundle-dev-app/issues/275)) - ([6606900](https://github.com/roadiz/core-bundle-dev-app/commit/6606900f536d7fdade4240991c4b31200e846e2e))

### Features

- **(Rozier)** add EntityThumbnail custom element with async API endpoint ([#277](https://github.com/roadiz/core-bundle-dev-app/issues/277)) - ([1165325](https://github.com/roadiz/core-bundle-dev-app/commit/11653256ff1b3755695df37608a267a3caa55a41))
- **(badge/button)** add/update color class modifiers - ([9d04228](https://github.com/roadiz/core-bundle-dev-app/commit/9d0422878625fbffbfaadd786f43d4e3389e0d0b))
- improve importing embed document using only URL field ([#272](https://github.com/roadiz/core-bundle-dev-app/issues/272)) - ([190c7dc](https://github.com/roadiz/core-bundle-dev-app/commit/190c7dc3de2cccce8bce83ac59629ca80230e862))

### Refactor

- **(thumbnail)** replace ManagerRegistry with specific repositories - ([085b1ab](https://github.com/roadiz/core-bundle-dev-app/commit/085b1ab3ce5becd3134ed13b5e6644f79aabc46e))
- rename status to color - ([911483c](https://github.com/roadiz/core-bundle-dev-app/commit/911483c9fb330c3de0599cd7a0d03cad4fadc8bd))
- refactor all NodeType and NodesSources class-name resolution and improve `nodetypes:validate-files` ([#262](https://github.com/roadiz/core-bundle-dev-app/issues/262)) - ([8e9782f](https://github.com/roadiz/core-bundle-dev-app/commit/8e9782f78f612b991fa88751446b148e39ac0142))

### Styling

- add color modifier in rzButton - ([72753f4](https://github.com/roadiz/core-bundle-dev-app/commit/72753f43c61bdea6f438f2870cb58da2bb1675f8))

## [2.6.23](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.22...v2.6.23) - 2025-10-28

### Bug Fixes

- Remove length assertion from folder property - ([2866d03](https://github.com/roadiz/core-bundle-dev-app/commit/2866d031bdd59c8a162eb775252e48d90d2a221d))

### Features

- adds rz-button-group - ([5fd09da](https://github.com/roadiz/core-bundle-dev-app/commit/5fd09da983fe703464f3fb91b59ea9361c238339))

### Refactor

- **(controller)** align bulk node sources deletion logic with classic deletion - ([cb87c8f](https://github.com/roadiz/core-bundle-dev-app/commit/cb87c8f03985618ffc657beb16ded3f07a51f53a))
- **(controller)** allow bulkAction to dispatch custom events (delete), enhance type annotations for entity handling - ([b1cb075](https://github.com/roadiz/core-bundle-dev-app/commit/b1cb07579cbbe9064df4ef53c486c03493697bbf))
- rename button renderer - ([dbf63c0](https://github.com/roadiz/core-bundle-dev-app/commit/dbf63c01133120644802884487ebdeace24ac118))
- rename RzButton story and simplify button group selector - ([826dc9a](https://github.com/roadiz/core-bundle-dev-app/commit/826dc9a7995c8103f23caf49ad94d8bfd429d420))
- improve conditionnal content - ([79fb060](https://github.com/roadiz/core-bundle-dev-app/commit/79fb060cef6518679c28e5d3171a2711f7c7c116))
- remove radius modifier in RzButton and add RZButtonGroup - ([1e61564](https://github.com/roadiz/core-bundle-dev-app/commit/1e61564336e7bf784da7aebf35b1d29c80b22a8b))

## [2.6.22](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.21...v2.6.22) - 2025-10-27

### Bug Fixes

- **(document-handlers)** implement shared locking mechanism for async operations with Symfony Lock - ([86a884c](https://github.com/roadiz/core-bundle-dev-app/commit/86a884c030b2ef101304823023111be94ddd45b8))
- **(security)** update 2.1.x status to vulnerable - ([b5e1c8e](https://github.com/roadiz/core-bundle-dev-app/commit/b5e1c8ee34bbe8a09a810d909313fb090fd4c40d))

### Features

- generate iconify collection and update icon.story ([#264](https://github.com/roadiz/core-bundle-dev-app/issues/264)) - ([95c2644](https://github.com/roadiz/core-bundle-dev-app/commit/95c2644a94d3cf3c0feef65dd739b83b2f15af4e))

### Refactor

- use list to appendChild - ([48c4425](https://github.com/roadiz/core-bundle-dev-app/commit/48c44250da847c6a4a2af6c70e3a4fd6938e6451))

### Styling

- add border radius variant - ([f6e1d9e](https://github.com/roadiz/core-bundle-dev-app/commit/f6e1d9e568251edddc65f94a5cf8aec9af6742dc))

## [2.6.21](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.20...v2.6.21) - 2025-10-23

### Bug Fixes

- **(AbstractAdminController)** ensure proper access control in edit and delete actions passing subject - ([f35ca6b](https://github.com/roadiz/core-bundle-dev-app/commit/f35ca6b9367acde4583bbdd62130a53868cdbdbd))
- **(tags)** add default translation to tag retrieval ([#259](https://github.com/roadiz/core-bundle-dev-app/issues/259)) - ([2fdc8fd](https://github.com/roadiz/core-bundle-dev-app/commit/2fdc8fd13f9d17b9d5e1b8ac909f70cb5af75621))

### Refactor

- remove import of main style in story - ([a2df13b](https://github.com/roadiz/core-bundle-dev-app/commit/a2df13bdc275431a57c93c8582d92cba3fac2a87))
- update color story title - ([455d104](https://github.com/roadiz/core-bundle-dev-app/commit/455d1043ca4f6a45111369b462771f111f102ee6))

### Styling

- update story layout - ([0257c3a](https://github.com/roadiz/core-bundle-dev-app/commit/0257c3a1e9e71191549c7e62ee905c3e4eccda48))

## [2.6.20](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.19...v2.6.20) - 2025-10-21

### Documentation

- **(deploy)** update branch for deployment trigger - ([4e47172](https://github.com/roadiz/core-bundle-dev-app/commit/4e471721bbe5a640f41b3d0987f2c79f0628be46))

## [2.6.19](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.18...v2.6.19) - 2025-10-21

### Bug Fixes

- **(iconify)** rz collection format - ([dd87a67](https://github.com/roadiz/core-bundle-dev-app/commit/dd87a67e07f003bb4e131b65d483a59fc589920b))
- Use order by `nodeTypeName` instead of `nt.name`. The relation doesn't exist anymore. - ([6f2cdbb](https://github.com/roadiz/core-bundle-dev-app/commit/6f2cdbb616afdacddb7fc85940a2c7bd703f1e6f))
- undo media query update in .less file  ([#245](https://github.com/roadiz/core-bundle-dev-app/issues/245)) - ([3b9335d](https://github.com/roadiz/core-bundle-dev-app/commit/3b9335d6df6f5a2f6caec0623b5c280fe8f87c3c))
- update import path - ([524ff24](https://github.com/roadiz/core-bundle-dev-app/commit/524ff249cd6e6f35112a876f3e194cf6748bbd48))

### Documentation

- Update index.md with new features grid - ([b57ca98](https://github.com/roadiz/core-bundle-dev-app/commit/b57ca98a2a49e59fc0e5a804625eebb12f06c524))
- update AGENTS.md with project and contribution guidelines - ([d79d40b](https://github.com/roadiz/core-bundle-dev-app/commit/d79d40b7bb207da569f34310a30bf306cb7157bb))
- add project overview and folder structure to AGENTS.md - #227 ([#236](https://github.com/roadiz/core-bundle-dev-app/issues/236)) - ([0381fc1](https://github.com/roadiz/core-bundle-dev-app/commit/0381fc14aa7c25be7b224c661514c1fdb6e810f9))

### Features

- **(Rozier)** add RzWorkspaceItem - ([5ccc67e](https://github.com/roadiz/core-bundle-dev-app/commit/5ccc67e45aa861a4c48d62645fd914d82e6f7252))
- **(Rozier)** add bookmarks section to admin menu and dashboard, fixed admin menu JS mobile events - ([86633df](https://github.com/roadiz/core-bundle-dev-app/commit/86633df7993f886a2aeb8c9b4b9740fa7c411639))
- **(TS)** add all the directories process by Vite to the TS config - ([a88645f](https://github.com/roadiz/core-bundle-dev-app/commit/a88645ffe9fc105dae6b2aaab51bc112f3f31e7d))
- **(storybook)** init lazy custom elements - ([bc8023a](https://github.com/roadiz/core-bundle-dev-app/commit/bc8023a15c715dac845e5c504d057d232055662d))
- add rz-workspace-item story and style - ([ad29f9a](https://github.com/roadiz/core-bundle-dev-app/commit/ad29f9a5e4c106b99d441ef8fb92e2b86e431793))
- Add postcss plugins for rem units + custom media queries - ([c4c5bb9](https://github.com/roadiz/core-bundle-dev-app/commit/c4c5bb9f33a96ad689ef81788cbae0c765215d35))
- typography style - ([55ac33d](https://github.com/roadiz/core-bundle-dev-app/commit/55ac33da28b7cde929c74b14eed9290ba128846e))
- remove global style - ([0f90c87](https://github.com/roadiz/core-bundle-dev-app/commit/0f90c87d28fef326769239c83970f91c620e2490))
- Add theme style logic ([#238](https://github.com/roadiz/core-bundle-dev-app/issues/238)) - ([a395551](https://github.com/roadiz/core-bundle-dev-app/commit/a395551e22c4a4fb6246b18cee284bc13e446322))
- add colors palette story - ([cbf16f4](https://github.com/roadiz/core-bundle-dev-app/commit/cbf16f45ad2eaec8d23cd5fe507acfae70878ddf))
- add Colors story - ([21f7807](https://github.com/roadiz/core-bundle-dev-app/commit/21f7807ab9d3e2b834580a9d88471fdd5348271b))
- add RzFileUpload custom element - ([cc2126e](https://github.com/roadiz/core-bundle-dev-app/commit/cc2126e2037ddc02952a124bad3352e996bd23fc))
- use DropzoneOptions interface - ([3afd625](https://github.com/roadiz/core-bundle-dev-app/commit/3afd625a8a6dde625d141e2348cc787b04c7340b))
- add RzFileUpload component - ([639f49a](https://github.com/roadiz/core-bundle-dev-app/commit/639f49aa60a4b8265c68e234aa0b0d9a356a300f))
- add text css files and storie - ([83f829d](https://github.com/roadiz/core-bundle-dev-app/commit/83f829da4c1726766bb33dcd4ea5b9f167a50c3e))
- setup postcss-pxtorem - ([21a511d](https://github.com/roadiz/core-bundle-dev-app/commit/21a511d91a192d32454e792c86aea0fad5dcb882))
- Introduce `projectLogoUrl` configuration to replace admin image usage ([#234](https://github.com/roadiz/core-bundle-dev-app/issues/234)) - ([2eaa412](https://github.com/roadiz/core-bundle-dev-app/commit/2eaa4122ef8a694b4c4c52e3816eb6e2c01459de))
- supports customized built-in element - ([821cf95](https://github.com/roadiz/core-bundle-dev-app/commit/821cf95771a74f732ccb42c619548ecff7af83b5))
- add rz-button - ([2bb3b7c](https://github.com/roadiz/core-bundle-dev-app/commit/2bb3b7c6ae19bd7f2131de16a4c22aa42227e82f))
- init rz-button style - ([8cc77fa](https://github.com/roadiz/core-bundle-dev-app/commit/8cc77fa5d3e0f5737247137b6ee89fb3c4b65ad6))

### Performance

- use only specific iconify json module instead build all collections - ([bf940c1](https://github.com/roadiz/core-bundle-dev-app/commit/bf940c19eceaae75c96887310b9a1de2413d80c0))

### Refactor

- **(services)** remove deprecated Xlsx service - ([5c2cf9e](https://github.com/roadiz/core-bundle-dev-app/commit/5c2cf9e3cb697f36232036baa59ea0ac86f841cb))
- **(ui)** simplify translation bar markup and classes - ([a20fe28](https://github.com/roadiz/core-bundle-dev-app/commit/a20fe28a27c027fb85a4d23c9c0a38c1d70b01e4))
- keep story as flat file - ([66e208c](https://github.com/roadiz/core-bundle-dev-app/commit/66e208ce445e24d1fe5bc4cae73780984229b859))
- split utils rzButton integration in differents files - ([66c4b27](https://github.com/roadiz/core-bundle-dev-app/commit/66c4b27624237d18f5ea04f265eab791a9ea15bf))
- set standalone story file - ([1901069](https://github.com/roadiz/core-bundle-dev-app/commit/19010697c5dd05d2802ebb36690386c8b2904d63))
- add type assertion check - ([7d39a19](https://github.com/roadiz/core-bundle-dev-app/commit/7d39a1993c2d74d5e33aa4d7d189f39d9dc2b553))
- rename var - ([ed9df85](https://github.com/roadiz/core-bundle-dev-app/commit/ed9df85e516bd747d28f06dd5d6c0d48a0e14766))
- improve type declaration - ([726f661](https://github.com/roadiz/core-bundle-dev-app/commit/726f66114140d22193ca844d0b72cd8eb580a6f6))
- add and use custom-element - ([3249a85](https://github.com/roadiz/core-bundle-dev-app/commit/3249a8544ab047620d2c4c4e94f81e449dfd8ef9))
- rename folder and story file - ([c412625](https://github.com/roadiz/core-bundle-dev-app/commit/c4126257360e1090672ea9de6500152bab541079))
- rename type - ([c314741](https://github.com/roadiz/core-bundle-dev-app/commit/c314741eb635d5176156b82166857d1b94d04784))
- update rz-workspace-item styles and integrate into main.css - ([e86df0b](https://github.com/roadiz/core-bundle-dev-app/commit/e86df0b3df756b65df60f321ac1778e359f3388d))
- don't use pcss extension - ([daf5088](https://github.com/roadiz/core-bundle-dev-app/commit/daf5088b86eb259ccabc0c04ffc2916d775613c2))
- add custom media imports and configuration - ([b5125fa](https://github.com/roadiz/core-bundle-dev-app/commit/b5125fac78c810ebf0c3c5d9d7cfdbb644ad138b))
- remove unused screen size variables and update media queries - ([33d60f1](https://github.com/roadiz/core-bundle-dev-app/commit/33d60f1d6a52b64be7beb65d5ff7041b4b01e369))
- update media queries to use custom media features - ([0920693](https://github.com/roadiz/core-bundle-dev-app/commit/0920693c8a40ee2297488bc2bb65ebc4033afaa7))
- remove unused media constants and postcss-simple-vars plugin - ([438dc47](https://github.com/roadiz/core-bundle-dev-app/commit/438dc470f4c95b8ae7788aefc6e8288842b2d996))
- improve comment and code understanding - ([bd38930](https://github.com/roadiz/core-bundle-dev-app/commit/bd38930b2720270776f83ce7c735f0f3fdf1e106))
- don't inject app style in storybook stories, and rename css file - ([0d0b346](https://github.com/roadiz/core-bundle-dev-app/commit/0d0b3469bb198e775d1f6177185df9d385e19996))
- separate story and utils functions - ([e0eca0a](https://github.com/roadiz/core-bundle-dev-app/commit/e0eca0a3079c3629a0f1c291a15a9a9ed2ea6b5e))
- rename file and vars - ([77354a7](https://github.com/roadiz/core-bundle-dev-app/commit/77354a7fa63465950873a613e19479c3e65e6e83))
- move constants folder - ([60a5f66](https://github.com/roadiz/core-bundle-dev-app/commit/60a5f66c967ed58c455229ad469efef4a4d4c4ed))
- remove invalid disabled selector - ([121d04d](https://github.com/roadiz/core-bundle-dev-app/commit/121d04d34f9af0cc6b93e15eb9cbdc00c2a7c65b))

### Styling

- **(RzButton)** add "onDark" modifier - ([67798ec](https://github.com/roadiz/core-bundle-dev-app/commit/67798eca918c4f5599c44c00049d9b99ba71b8b3))
- **(upload)** fix border property duplication - ([7793f0d](https://github.com/roadiz/core-bundle-dev-app/commit/7793f0d1bc73dee29a4c8754d10c841bd08caed0))
- fix nested selector - ([16e219e](https://github.com/roadiz/core-bundle-dev-app/commit/16e219e44ef10ddff3b35691e2bfffa17442ea8f))
- add on--dark style - ([646c578](https://github.com/roadiz/core-bundle-dev-app/commit/646c5787c797a02704be8cdd388c99119c7add20))
- update theme var value - ([d47c260](https://github.com/roadiz/core-bundle-dev-app/commit/d47c2608a7302e5d5f6d3f42520e0bb1fd2b8191))
- set cursor pointer by default - ([21fdfcc](https://github.com/roadiz/core-bundle-dev-app/commit/21fdfcc42d391c26b85771727647cae99c54ebcc))
- add rz-workspace-item.css file - ([b7b2d92](https://github.com/roadiz/core-bundle-dev-app/commit/b7b2d9278eca1f530a2fcc04fc4f0ffba5fbb2ff))
- add common style for storybook - ([07c133b](https://github.com/roadiz/core-bundle-dev-app/commit/07c133be5a81f38fb22cfe0668d39d950d6e6b51))
- init story - ([0dd3d08](https://github.com/roadiz/core-bundle-dev-app/commit/0dd3d08a4574ddf6f85ac58da5a3e6529b67e64c))
- apply old style with new css workflow - ([c22fd47](https://github.com/roadiz/core-bundle-dev-app/commit/c22fd47f721de6e80ea8a5540d6939ce117e2440))
- fix css var name - ([1c9162e](https://github.com/roadiz/core-bundle-dev-app/commit/1c9162eec5bb60d90c85ee1f7b8683fd07b85632))
- add font-family fallback - ([34b362d](https://github.com/roadiz/core-bundle-dev-app/commit/34b362d468002b9ab4abad7c2ff42a11c0259940))
- remove responsive style for default rz-button class - ([2c8ff19](https://github.com/roadiz/core-bundle-dev-app/commit/2c8ff196da29a6c93931faf28b8c67e449896f54))
- remove responsive sizes - ([d6b20ec](https://github.com/roadiz/core-bundle-dev-app/commit/d6b20ec8a35a26a160466496729c334b9227580d))
- simplify and remove duplicated style - ([1efacaf](https://github.com/roadiz/core-bundle-dev-app/commit/1efacafc27a7f4b1b33cb3ad9a4cf99e7f22e868))
- use css color instead explicit value - ([343a38c](https://github.com/roadiz/core-bundle-dev-app/commit/343a38c25f0245ef6f2a5b4760be0cda343510e3))
- improve default rz-button style - ([664233a](https://github.com/roadiz/core-bundle-dev-app/commit/664233a68a196101ccf8296e7646589ccbf8e804))
- update stories and add breakpoint style - ([1f9c03b](https://github.com/roadiz/core-bundle-dev-app/commit/1f9c03b4b67a508711f4953933b18b0892a2daf5))
- adapt to icon usage - ([ee85603](https://github.com/roadiz/core-bundle-dev-app/commit/ee8560381292e816d17a5134335c74da8a5afa81))

## [2.6.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.17...v2.6.18) - 2025-10-09

### Bug Fixes

- Refactor the 'documentExists' method to return '?DocumentInterface' instead of 'bool' to ensure an idempotent response when creating an embed. - ([56a2f77](https://github.com/roadiz/core-bundle-dev-app/commit/56a2f774fc794872db713c48cf3eef3879c9a628))

### Features

- add Prettier - ([eb9e06b](https://github.com/roadiz/core-bundle-dev-app/commit/eb9e06b4b1e931bb2102e85b17b1498187e76537))
- setup prettier - ([6af5718](https://github.com/roadiz/core-bundle-dev-app/commit/6af5718614f070050a96a7b451619eac052e94f3))

### Refactor

- Update `documentExists` signature and introduce `getExistingDocument` for improved consistency and deprecation handling - ([cbdcb35](https://github.com/roadiz/core-bundle-dev-app/commit/cbdcb35793817148b437d5fc9e16b875d8d0afc0))

## [2.6.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.16...v2.6.17) - 2025-10-06

### Bug Fixes

- **(CacheController)** update autowire attribute syntax for cache clearer service - ([7eac724](https://github.com/roadiz/core-bundle-dev-app/commit/7eac7244c94054cc002c8aa47066155682a0a583))
- **(ChildrenNodesField)** TS error - ([db5c093](https://github.com/roadiz/core-bundle-dev-app/commit/db5c09354cf8df68a2f6727ac6b6e1a96738f796))
- **(ChildrenNodesField)** do not use Promise async executor - ([6b85388](https://github.com/roadiz/core-bundle-dev-app/commit/6b8538825d2f54639528615e85899736dac089cb))
- **(DocumentPruneOrphansCommand)** Enhance dry-run output and track paths to prune - ([77c555e](https://github.com/roadiz/core-bundle-dev-app/commit/77c555e593f4e89a205b12d30ea59b4e374d512b))
- **(NodeTreeContextualMenu)** use try/catch for postNodeUpdate() - ([84bce86](https://github.com/roadiz/core-bundle-dev-app/commit/84bce8635095797b4b6417c32d46896a60961842))
- **(NodeTreeContextualMenu)** ensure loader is always hidden even if error occurs - ([a31cd35](https://github.com/roadiz/core-bundle-dev-app/commit/a31cd359f3e58eea8eb8c7ba0f1de9c937c83725))
- **(StackNodeTree)** use try/catch block for refreshNodeTree() - ([c536cc7](https://github.com/roadiz/core-bundle-dev-app/commit/c536cc7c26b22fa2106710c208cab40ba718ba2e))
- **(editorconfig)** update indentation rules for Rozier files - ([02b5b2a](https://github.com/roadiz/core-bundle-dev-app/commit/02b5b2ad44a981bb9f14ef1498f008e10688a600))
- **(iconify)** output file format - ([0f9b301](https://github.com/roadiz/core-bundle-dev-app/commit/0f9b301c9cd60784a3e6d143527a5f3cc0200297))
- **(vite)** config regression - ([d6179f0](https://github.com/roadiz/core-bundle-dev-app/commit/d6179f054575a486303f740b1dbb2d4fd5c24930))
- add polyfill for Safari - ([471edeb](https://github.com/roadiz/core-bundle-dev-app/commit/471edeb85161ba6852328fe1939f7e12fdc80911))
- TS errors - ([3f1cd9d](https://github.com/roadiz/core-bundle-dev-app/commit/3f1cd9d42bcbafb66abc831ad56c41bd1a597f78))
- remove unused vars - ([0473a41](https://github.com/roadiz/core-bundle-dev-app/commit/0473a41e81c09f875e98ffbcc6f88062961e70b1))

### CI/CD

- update deployment workflow for VitePress documentation to trigger on production tags - ([dc42908](https://github.com/roadiz/core-bundle-dev-app/commit/dc42908610b262daf13919d106a7ee84665ee1e2))
- dockerized Storybook - ([ae9f023](https://github.com/roadiz/core-bundle-dev-app/commit/ae9f0234ff6907882f826fd6822073cca8ec89fd))

### Features

- **(Rozier)** upgrade ESLint to v9 - ([315e1b4](https://github.com/roadiz/core-bundle-dev-app/commit/315e1b47688e72944b415717da7b073954f0666f))
- lazy load custom built-in elements - ([1ce3d39](https://github.com/roadiz/core-bundle-dev-app/commit/1ce3d390a8a7a6ff048ad8fdb10d8de66510c65c))
- replace standard save buttons with RzSaveButton customized built-in element - ([9fb7e69](https://github.com/roadiz/core-bundle-dev-app/commit/9fb7e6920044a89e312f018cd9d8e9b3df4f08a8))
- add eslint stylistic - ([ce971f8](https://github.com/roadiz/core-bundle-dev-app/commit/ce971f81057c5d3322207c11d6625863cf7366a2))
- upgrade to eslint v9 + add config - ([2b7a592](https://github.com/roadiz/core-bundle-dev-app/commit/2b7a5925bfde0e25df2239533101ad6162b8aa55))
- Convert ColorInput to custom-element - ([002068d](https://github.com/roadiz/core-bundle-dev-app/commit/002068db04011fb75a116dfd8cda35ee50e669d2))
- add icons - ([ac1ba69](https://github.com/roadiz/core-bundle-dev-app/commit/ac1ba69b193757cdd4475906e223756b9a94d554))
- storybook-docker - ([829854d](https://github.com/roadiz/core-bundle-dev-app/commit/829854d768c938118dfd95ced54c580146562dc6))

### Refactor

- remove css theme file - ([5e07aeb](https://github.com/roadiz/core-bundle-dev-app/commit/5e07aebc325da134124ec490da14f059aacfb971))
- use external method to render icon element - ([51d930c](https://github.com/roadiz/core-bundle-dev-app/commit/51d930cd6c4224929ba0145fad68d4a9f26eebde))
- update selector rules - ([91025db](https://github.com/roadiz/core-bundle-dev-app/commit/91025db2edd6c94094877e6898273a934c69b863))
- update iconify plugin - ([c583747](https://github.com/roadiz/core-bundle-dev-app/commit/c5837476d0ab1fef0ff4de4472c6f83b419f9972))
- update folder structure and naming - ([e4322b5](https://github.com/roadiz/core-bundle-dev-app/commit/e4322b5632bf0d52b0d6db6d8606ba037504010f))
- update folder structure for rz icons files - ([7b3fa2f](https://github.com/roadiz/core-bundle-dev-app/commit/7b3fa2f1027d7668b9ec5a3740be085c115400cd))
- rename vars - ([3cd036e](https://github.com/roadiz/core-bundle-dev-app/commit/3cd036e97e9f254026efcc1c026dfefec9f7aac3))

### Styling

- remove css theme file - ([e054a33](https://github.com/roadiz/core-bundle-dev-app/commit/e054a33df3542fad5492ea3d019b4b8a6c816a06))

## [2.6.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.15...v2.6.16) - 2025-09-29

### Bug Fixes

- **(DocumentLifeCycleSubscriber)** Ignore UnableToDeleteFile exception during document deletion - ([d73b0d1](https://github.com/roadiz/core-bundle-dev-app/commit/d73b0d19a59071de88daf0c3248090cc183ef68e))

### Features

- **(Folder, Tag)** Create recursively parent folder and tag when using findOrCreateByPath method - ([ebe7689](https://github.com/roadiz/core-bundle-dev-app/commit/ebe76896e5a7240c82c4651b0f892c7fbf60f877))

## [2.6.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.14...v2.6.15) - 2025-09-29

### Bug Fixes

- update @assets alias - ([30b12fa](https://github.com/roadiz/core-bundle-dev-app/commit/30b12fa56ef8553cf7eecb9d91529fe7e85a9245))

### Features

- **(Document)** Make sanitization optional for Document::setFilename method (default: true) - ([b504704](https://github.com/roadiz/core-bundle-dev-app/commit/b504704ffa5bb9d8ff29591fc68409c7c30132e9))
- add Storybook - ([acc0c5f](https://github.com/roadiz/core-bundle-dev-app/commit/acc0c5fc2e70cc9bad125e9a16114a5f4e5ac4a0))
- Add back-office bookmarks configurable links ([#201](https://github.com/roadiz/core-bundle-dev-app/issues/201)) - ([377f376](https://github.com/roadiz/core-bundle-dev-app/commit/377f376c8a9510c9870d92e00e42905a84c8350f))
- Added new shadow nodes and AbstractSingleNodeTypeController helper to build custom back-office entries ([#192](https://github.com/roadiz/core-bundle-dev-app/issues/192)) - ([f1e6bdb](https://github.com/roadiz/core-bundle-dev-app/commit/f1e6bdb6c45525be1ffd7c4a6f4c30d23984ca48))
- add vite-plugin-iconify-collection - ([d99e645](https://github.com/roadiz/core-bundle-dev-app/commit/d99e645169bdc843a507acee6732b3c00d13bb3c))
- wip add RZIcon component and setup custom iconify collection - ([3504ab3](https://github.com/roadiz/core-bundle-dev-app/commit/3504ab32291f18bbae89b02e7962fad83f7e7a16))
- Add Deepl translator to markdown fields ([#185](https://github.com/roadiz/core-bundle-dev-app/issues/185)) - ([e659ea1](https://github.com/roadiz/core-bundle-dev-app/commit/e659ea16cbca4a17f012dd3d42b0b6e9301bf363))
- Implement RFC 7807 compliant error responses for contact-forms and custom-forms ([#186](https://github.com/roadiz/core-bundle-dev-app/issues/186)) - ([3016f1c](https://github.com/roadiz/core-bundle-dev-app/commit/3016f1c5f7c7010e0c009fa7e460fc0a79dd05d1))

### Refactor

- updates icons and add story - ([9acdb3f](https://github.com/roadiz/core-bundle-dev-app/commit/9acdb3fe40cf2ac04acb18f5b9b473c75fe6eaed))
- update css file structure - ([f1d5539](https://github.com/roadiz/core-bundle-dev-app/commit/f1d5539daae7a8a3776c6c3e9085694c14e3ce65))
- update css files, and remove theme file - ([d7915df](https://github.com/roadiz/core-bundle-dev-app/commit/d7915df0324daa44b5928045049c74a65d8a96a7))
- centralize css file import in main.css - ([2e24778](https://github.com/roadiz/core-bundle-dev-app/commit/2e2477870e8bc3d457e51a5674b1ecc87a67eda0))
- remove RZIcon component and export json collection, add icon name option to filter icons - ([4e6b873](https://github.com/roadiz/core-bundle-dev-app/commit/4e6b8730d7506a83336ea1822b16a2677dd76d17))
- simplify RZIcon component - ([8ce3bef](https://github.com/roadiz/core-bundle-dev-app/commit/8ce3beffbfb208f0334e5d433e546e310555446d))
- add index for exported files - ([a569f05](https://github.com/roadiz/core-bundle-dev-app/commit/a569f054bba10d1a1ed19d233db8b55cff68ad72))
- Replace spaceless with button groups in two-factor authentication templates - ([6ef13b2](https://github.com/roadiz/core-bundle-dev-app/commit/6ef13b2ca35260e3092da1e7d818b71332854144))

### Styling

- add global css vars files - ([6db3312](https://github.com/roadiz/core-bundle-dev-app/commit/6db331219aa49aa99e042d17b0322f77332e4a41))

## [2.6.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.13...v2.6.14) - 2025-09-19

### Bug Fixes

- **(DownloadedFile, StringHandler)** Remove double extensions from image filenames for compatibility - ([842b9c2](https://github.com/roadiz/core-bundle-dev-app/commit/842b9c2598aba2dc4a17808bf1f7f95b25c80e03))

### Refactor

- **(RoadizRozierBundle)** Upgrade pnpm to version 10.17.0 and fixed audit dependencies - ([63617e0](https://github.com/roadiz/core-bundle-dev-app/commit/63617e017aecfca3e2779db657379b70523549a0))

### Testing

- Add tests for filename sanitization with various double extensions - ([992d083](https://github.com/roadiz/core-bundle-dev-app/commit/992d0830e3ea4aad2cdf5deed30cd2979e058978))

## [2.6.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.12...v2.6.13) - 2025-09-18

### Bug Fixes

- **(SettingsSaveButtons)** Fix SettingsSaveButtons form selection - ([935e884](https://github.com/roadiz/core-bundle-dev-app/commit/935e884bb710a0337787e27f13db6223e3ad5975))
- Change outDir vite build and rebuild - ([d574d61](https://github.com/roadiz/core-bundle-dev-app/commit/d574d61ceb122df697af585188fad6c84d02884a))

### Refactor

- Replace anchor tags with buttons for better accessibility and consistency, removed unused twig templates for thumbnails - ([485fea2](https://github.com/roadiz/core-bundle-dev-app/commit/485fea298f2aefb20be3af8672531b8306ecfbdc))
- Use Docker for Rozier assets and Vitepress development with hot reload support - ([341493e](https://github.com/roadiz/core-bundle-dev-app/commit/341493e0793b5433e02e980812127becf3dc5869))

## [2.6.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.11...v2.6.12) - 2025-09-15

### Features

- **(CustomFormAnswer)** Add event for submitted custom form answers and test email notification - ([9baee77](https://github.com/roadiz/core-bundle-dev-app/commit/9baee77aae8b71be770bb832eccbb838d9e9fa86))

## [2.6.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.10...v2.6.11) - 2025-09-15

### Bug Fixes

- **(NodeTreeContextualMenu)** Include duplicate-node in actions query selector - ([8382655](https://github.com/roadiz/core-bundle-dev-app/commit/8382655cc3388dd11d7218b14d960d011c384882))

## [2.6.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.9...v2.6.10) - 2025-09-15

### Bug Fixes

- **(AbstractEmbedFinder)** Remove final annotation from getIFrame method - ([fc9781c](https://github.com/roadiz/core-bundle-dev-app/commit/fc9781c38a68987529659ec7b51214ec9f181704))
- **(NodesSourcesRepository)** Update return types for methods and optimize parent ID retrieval - ([709d03b](https://github.com/roadiz/core-bundle-dev-app/commit/709d03bd5857ffb9d07d629c15bca3846a921fb4))

### Refactor

- **(NodeRepository)** Add method to retrieve all ancestors for a node using Recursive CTE - ([29a4cb7](https://github.com/roadiz/core-bundle-dev-app/commit/29a4cb7ceb052427a0ffce084710bbacfc355222))

### Testing

- Enhance error messages for database connection issues in ArticleTest and OfferTest - ([c5d4030](https://github.com/roadiz/core-bundle-dev-app/commit/c5d40308adb095bf86d7097ff3e9003d6b9bacaf))
- Added PageHierarchyTest to compare node graph walking and findAllAncestors recursive CTE outputs - ([a1dbe2f](https://github.com/roadiz/core-bundle-dev-app/commit/a1dbe2fb0945bbc7b30c38439582482dde1ae26a))

## [2.6.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.8...v2.6.9) - 2025-09-11

### Bug Fixes

- **(EntityGenerator)** Update NodesSourcesRepository type hints and fix properties typing for `decimal` and `integer` node-type fields - ([7eec5b8](https://github.com/roadiz/core-bundle-dev-app/commit/7eec5b8e1cbaf33d603e8705b1acdc55da0de531))
- **(RozierBundle)** Refactor access control and update action visibility based on permissions in node contextualMenu.html.twig - ([a1faa40](https://github.com/roadiz/core-bundle-dev-app/commit/a1faa405ac0adcbb54ba00fba93eb40355bb0a0f))

### Refactor

- **(Security)** Refactor Voter classes to use AccessDecisionManager, made NodeVoter.php inheritable from project scope - ([46249a4](https://github.com/roadiz/core-bundle-dev-app/commit/46249a4420529dbc9a29416bb7a0caf7209f6b9a))

## [2.6.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.7...v2.6.8) - 2025-09-10

### Bug Fixes

- Handle sanitization failure in DocumentSvgMessageHandler - ([69292e3](https://github.com/roadiz/core-bundle-dev-app/commit/69292e35de96906ffd1cedf471cad83d2b7ed7ff))
- Update enshrined/svg-sanitize dependency to version ^0.22 - ([01bc6e9](https://github.com/roadiz/core-bundle-dev-app/commit/01bc6e9c4a6654777a9fcd2e3a83df6d1aaadb54))
- Exclude SVG documents from DocumentSizeMessageHandler - ([708755c](https://github.com/roadiz/core-bundle-dev-app/commit/708755ccd0b7fa8cc14d38eba7f8555bf1363540))

## [2.6.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.6...v2.6.7) - 2025-09-10

### Bug Fixes

- Add `hl.bs.type` highlighting configuration with the default value `WORD`. - ([40b1843](https://github.com/roadiz/core-bundle-dev-app/commit/40b1843280ed0712f1ab6be9cfd2339bd395b0d7))

### Features

- Set default highlighting configuration using enums in NodesSourcesSearchController - ([286ae47](https://github.com/roadiz/core-bundle-dev-app/commit/286ae47740cd743227b3a3bf2955d5612dc6159b))
- Refactor highlighting types and methods for improved clarity and extensibilty - ([1e1c945](https://github.com/roadiz/core-bundle-dev-app/commit/1e1c94554afecb2d884901014e7d0d15f6ec11d6))
- Use enum for `hl.bs.type` highlighting configuration - ([6d6ef4c](https://github.com/roadiz/core-bundle-dev-app/commit/6d6ef4c293309f03142ce77f6b3648c08dd9f119))

## [2.6.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.5...v2.6.6) - 2025-09-09

### Bug Fixes

- **(Rozier)** Vue initialization with custom elements ([#175](https://github.com/roadiz/core-bundle-dev-app/issues/175)) - ([41dbf43](https://github.com/roadiz/core-bundle-dev-app/commit/41dbf43f3203b890f01a247fd45127920a3def34))
- **(UserBundle)** Remove unnecessary read and validate flags from password reset and validation token processors - ([21ea092](https://github.com/roadiz/core-bundle-dev-app/commit/21ea092f20b34e13566c6f9ca23b809ca03fdb6b))
- **(hotspot)** add size attributes to image ([#169](https://github.com/roadiz/core-bundle-dev-app/issues/169)) - ([0a19019](https://github.com/roadiz/core-bundle-dev-app/commit/0a19019a680e519b251a9af065ad42f1f61fa9ea))
- **(hotspot)** preview opened behind the hotspot modal ([#168](https://github.com/roadiz/core-bundle-dev-app/issues/168)) - ([775d3a3](https://github.com/roadiz/core-bundle-dev-app/commit/775d3a38c5ddd519b34014c0a6958bd6fb93181d))

### CI/CD

- **(build-assets)** rename node-version-file to package_json_file in setup - ([a4f2fde](https://github.com/roadiz/core-bundle-dev-app/commit/a4f2fde9b4ce89ba9195d81fc60d89ebff370514))
- **(build-assets)** update Node.js version file path - ([a8ce2e3](https://github.com/roadiz/core-bundle-dev-app/commit/a8ce2e3cbcc16cc29aec612817552b4c7bb3c555))
- **(build-assets)** set working directory - ([0bbf474](https://github.com/roadiz/core-bundle-dev-app/commit/0bbf474885547e10a23e7ba396e032e73ed2fdd8))
- update linting process and add build assets workflow - ([a023e40](https://github.com/roadiz/core-bundle-dev-app/commit/a023e4016bb5cefb79f2a3328708407f27d8dab4))

### Features

- **(Rozier)** add base custom element ([#173](https://github.com/roadiz/core-bundle-dev-app/issues/173)) - ([fdedd1c](https://github.com/roadiz/core-bundle-dev-app/commit/fdedd1c8639d05630858e8488c4814234c577228))
- **(Rozier)** use lazy custom elements ([#172](https://github.com/roadiz/core-bundle-dev-app/issues/172)) - ([1a135b2](https://github.com/roadiz/core-bundle-dev-app/commit/1a135b24bd536a36b9de8057efdcbcff7f895a46))

### Refactor

- **(Rozier)** move /custom-elements to /custom-element - ([21f834d](https://github.com/roadiz/core-bundle-dev-app/commit/21f834d7b2ef627135f773418ec76968b146cec9))
- **(Rozier)** flatten structure ([#177](https://github.com/roadiz/core-bundle-dev-app/issues/177)) - ([e30eefa](https://github.com/roadiz/core-bundle-dev-app/commit/e30eefa3aa7ed43a41f16888fe79895de2412f9e))

### Styling

- **(documents)** Update layout to use flexbox for improved responsiveness - ([d6046b1](https://github.com/roadiz/core-bundle-dev-app/commit/d6046b1d9cfa360c4632901a7925db7a461e4005))
- **(hotspot)** improve image responsive sizing ([#167](https://github.com/roadiz/core-bundle-dev-app/issues/167)) - ([dc212d8](https://github.com/roadiz/core-bundle-dev-app/commit/dc212d875bb6a7ebd3a25ecebf46dffc9a28b5c4))

## [2.6.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.4...v2.6.5) - 2025-08-08

### Bug Fixes

- **(EntityGenerator)** Fixex missing ApiFilter attributes on `country` node-type fields - ([d09f9cb](https://github.com/roadiz/core-bundle-dev-app/commit/d09f9cb2deb3e28cfa9664b7dde5017bbd957a93))

### Styling

- **(contextualMenu)** Fixed node duplicated action and switched from links to buttons - ([4ca6f8f](https://github.com/roadiz/core-bundle-dev-app/commit/4ca6f8f9058569b93fb9d645dcb6880a22ea8675))

## [2.6.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.3...v2.6.4) - 2025-08-08

### Bug Fixes

- **(Rozier)** fixed Security _target_path using ajax fetch routes by adding X-Requested-With: 'XMLHttpRequest' headers - ([39f946d](https://github.com/roadiz/core-bundle-dev-app/commit/39f946d66895bcda45d59549edc6016421ca1fff))
- **(User)** fixed JS when no main-trees available - ([78aed8f](https://github.com/roadiz/core-bundle-dev-app/commit/78aed8f5e55e609bdd0bf25f32a588cc008bf7c8))
- **(User)** remove user credential expiration when changing password - ([9a08413](https://github.com/roadiz/core-bundle-dev-app/commit/9a08413575d16a9b900822fd80048afc53a75ff9))
- **(User)** remove redundant password validation constraints - ([176ff73](https://github.com/roadiz/core-bundle-dev-app/commit/176ff73e0a214523eac22672b60c8422f5cbd6c5))
- do not declare a messenger transport for scheduler_default - ([94376b1](https://github.com/roadiz/core-bundle-dev-app/commit/94376b1522bb3d38675826c70d5bd94dc0ae015a))

### Refactor

- **(LogTrail)** allow nullable Request parameter in publishConfirmMessage and publishErrorMessage methods - ([f2a8b03](https://github.com/roadiz/core-bundle-dev-app/commit/f2a8b03cb9cca55bc232c58cb88ba4f98ced1f4c))

## [2.6.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.2...v2.6.3) - 2025-08-07

### Bug Fixes

- **(ContactFormManager)** Add missing setRecipients method to replace old setReceiver one - ([4902991](https://github.com/roadiz/core-bundle-dev-app/commit/4902991d8e16867b8cc3e3bf8c4e3218e48548bd))

## [2.6.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.1...v2.6.2) - 2025-08-07

### Bug Fixes

- **(ContactFormManager)** Add missing customizable email title and subject to ContactFormManager - ([6d4effe](https://github.com/roadiz/core-bundle-dev-app/commit/6d4effed5a1b85c521866bfbce598f7b428f6b18))
- **(migration)** Fixed Version20250603212716: Dynamically drop indexes in migration for custom_forms, redirections, and webhooks - ([8bb17f5](https://github.com/roadiz/core-bundle-dev-app/commit/8bb17f5a8da63da8653e71c5c3332bb748005aaf))

### Documentation

- Update UPGRADE.md to include serializer.hydra_prefix in API Platform configuration - ([d08a58d](https://github.com/roadiz/core-bundle-dev-app/commit/d08a58d59e792b194f4144e8b8c2e5568764b285))

## [2.6.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.6.0...v2.6.1) - 2025-08-06

### Bug Fixes

- Fix migrations using MySQL function not available on MariaDB - ([9c56b34](https://github.com/roadiz/core-bundle-dev-app/commit/9c56b343332c437b9c71c4522c99822348d4db04))

### Testing

- Improved phpunit to test on MySQL and MariaDB - ([f757341](https://github.com/roadiz/core-bundle-dev-app/commit/f7573415e9e0bd07e8f63b0a35f87a1972b09f61))

## [2.6.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.32...v2.6.0) - 2025-08-06

### ⚠ Breaking changes

- Remove RoadizCompatBundle and moved all PHP from Rozier to RozierBundle ([#161](https://github.com/roadiz/core-bundle-dev-app/issues/161))
- Make `WebResponseDataTransformerInterface::transform` returns non-nullable `WebResponseInterface`
- Change your symfony version constraint to 7.3.* and
make require changes to your project code

- Added Symfony Scheduler #23
- Introduce CaptchaServiceInterface to make captcha generic and update all related services ([#138](https://github.com/roadiz/core-bundle-dev-app/issues/138))
- Moved `Themes\Rozier\Forms\DataTransformer\TagTransformer` to `RZ\Roadiz\CoreBundle\Form\DataTransformer\TagArrayTransformer` for transforming Tag entities to and from arrays
- `BaseDocumentInterface` extends `Comparable`, you must implement `public function compareTo($other): int`.
- Use nelmio/solarium-bundle to refactor all Solr services ([#118](https://github.com/roadiz/core-bundle-dev-app/issues/118))
- Remove Theme references from routing classes and Url generation
- Changed `ExplorerItemInterface` and `PersistableInterface` `getId` return type adding `Uuid`.
- Roadiz requires PHP 8.3 min ([#113](https://github.com/roadiz/core-bundle-dev-app/issues/113))
- Removed deprecated Themes\Rozier\Models\ModelInterface
- Make sure your project requires "api-platform/symfony":
"^3 || ^4" and "api-platform/doctrine-orm": "^3 || ^4"
- Archive DTO must be initialized with its constructor.
- `AbstractAdminController` and `AbstractAdminController`
constructor signatures changed to remove JMS serializer dependency,
removed Tag admin export and import

Related to #48
- NodesSourcesHeadInterface and FactoryInterface removed methods

### Bug Fixes

- **(CustomForm)** Fixed translation key - ([c84ad1b](https://github.com/roadiz/core-bundle-dev-app/commit/c84ad1b6026b95149c5266e8010f92a88d1acbaf))
- **(ManyToOneFieldGenerator)** Add optional `inversedBy` configuration property to defined the reverse property of a many-to-one relationship - ([d91415e](https://github.com/roadiz/core-bundle-dev-app/commit/d91415e8077fd0f960a7da8a3a6dcd194fef2318))
- **(Migration)** Remove unused indexes from custom_forms, redirections, and webhooks tables - ([02e6f03](https://github.com/roadiz/core-bundle-dev-app/commit/02e6f037349894cb3933344bff2d1d59bd2f72f9))
- **(Rozier)** Update response status code for validation errors and refine template logic - ([686225d](https://github.com/roadiz/core-bundle-dev-app/commit/686225da98f5efab06cb9a433b11ea887a6e4190))
- **(Rozier)** Use DocumentDto in NodeTreeWidget to optimize database queries - ([0b26d67](https://github.com/roadiz/core-bundle-dev-app/commit/0b26d67f6ffdd9d781b99c1ff33a444df2cc16b0))
- **(Rozier)** Update conditional logic for node publishing and rejecting actions in contextual menu - ([8dc28d9](https://github.com/roadiz/core-bundle-dev-app/commit/8dc28d91fd7cc3b99335be8c71ddb81ae8eadb92))
- **(Rozier)** Add max-width for tagautocomplete ([#97](https://github.com/roadiz/core-bundle-dev-app/issues/97)) - ([00f4b5e](https://github.com/roadiz/core-bundle-dev-app/commit/00f4b5e8f8d9d4357f9944f1d7aec663fab6518d))
- **(docs)** Deadlink - ([d28ca24](https://github.com/roadiz/core-bundle-dev-app/commit/d28ca24a1a620894f0a74d5b9268bac74d1ae22f))
- **(document)** Ensure getMimeType returns a default value if mimeType is null - ([509da4d](https://github.com/roadiz/core-bundle-dev-app/commit/509da4d33d1d8c371bae650194025899243b2826))
- **(document)** Filter out private documents when `findOneDisplayableDtoByNodeSource` - ([b894dbf](https://github.com/roadiz/core-bundle-dev-app/commit/b894dbf02c013f01f5f9ed28b944747515915b94))
- Ensure that every node nodes-sources publishedAt is set to now() when a node is published. - ([414220e](https://github.com/roadiz/core-bundle-dev-app/commit/414220e9744618e542a67ed39ece5e77ee5f7476))
- simplify permission check in NodeVoter for realm access with `ROLE_ACCESS_REALM_NODES` - ([52caf6a](https://github.com/roadiz/core-bundle-dev-app/commit/52caf6a60864fe5ca60f8cbb9e78b643b042a59a))
- document preview ([#150](https://github.com/roadiz/core-bundle-dev-app/issues/150)) - ([e428a89](https://github.com/roadiz/core-bundle-dev-app/commit/e428a897625bc27db92d4e8147a155b3d53a8214))
- Remove unused indexes from users table in migration - ([e7dcdc4](https://github.com/roadiz/core-bundle-dev-app/commit/e7dcdc41ae834bfbcd437b49c5d1694443bc028f))
- Remove Override attribute from getId methods in SequentialIdTrait and UuidTrait - ([28f3dfa](https://github.com/roadiz/core-bundle-dev-app/commit/28f3dfaee6196b82285a6b8e0ae8c102017a102b))
- Do not generate skolem ID on treeWalker since update api-platform v4.1.18 - ([9175137](https://github.com/roadiz/core-bundle-dev-app/commit/9175137252040b777a150cfc52e714599fc51afa))
- Do not log "login success" every time a JWT is validated (each request on api firewall) - ([d53a240](https://github.com/roadiz/core-bundle-dev-app/commit/d53a2408d1d3fc4b3205c63b2577f4c6490e0121))
- Remove "replace" from composer.json - ([7131f50](https://github.com/roadiz/core-bundle-dev-app/commit/7131f50bf1b3906d7c20547ccc234f421aaec153))

### Documentation

- **(solr)** Add Solr configuration for cloud support and update documentation - fix #71 - ([40ff2f1](https://github.com/roadiz/core-bundle-dev-app/commit/40ff2f1f3b512320741d543abf39f10d6eb30560))
- Add Twig documentation for building classic websites and enhance block rendering - ([5210119](https://github.com/roadiz/core-bundle-dev-app/commit/52101193f5fa9132306e7bf3d89d189bcc6864a1))
- enhance security documentation and update switch_user role in security configuration - ([13e168b](https://github.com/roadiz/core-bundle-dev-app/commit/13e168b09de2ffc3a95871eed06f73e2ed34b6fd))
- add security and roles section to documentation, fixes #135 - ([dcc45c1](https://github.com/roadiz/core-bundle-dev-app/commit/dcc45c154dec33fa83dc9bf8c8b4ce4deda5e668))
- Update UPGRADE.md to reflect changes in captcha form types and configuration - ([93fec03](https://github.com/roadiz/core-bundle-dev-app/commit/93fec031500f5618a5129cec56bc9bdffbb660b9))
- add DocumentDto to expose NodesSources documents with hotspot and imageCropAlignment properties - ([7622a03](https://github.com/roadiz/core-bundle-dev-app/commit/7622a03fe5a98b9ae397a22774331612d64bc78f))
- Update README with Solr configuration and usage details ([#120](https://github.com/roadiz/core-bundle-dev-app/issues/120)) - ([361f60f](https://github.com/roadiz/core-bundle-dev-app/commit/361f60fd83877b1b08008ee0b2938c796cd3ac67))
- Update VitePress configuration for main/develop environments 4 - ([46a8abc](https://github.com/roadiz/core-bundle-dev-app/commit/46a8abcac6a3623764b3e193b44218511bcf51cf))
- Update VitePress configuration for main/develop environments 3 - ([285ca6e](https://github.com/roadiz/core-bundle-dev-app/commit/285ca6e8f24deab2a5b6735c297f91f29b984bf6))
- Update VitePress configuration for main/develop environments 2/2 - ([f879dd2](https://github.com/roadiz/core-bundle-dev-app/commit/f879dd2c3631a465674b2012545944a950d8addd))
- Update VitePress configuration for main/develop environments - ([dd2a40c](https://github.com/roadiz/core-bundle-dev-app/commit/dd2a40c3e0a5be3819ea07d3458cec922ab6236c))
- Update UPGRADE.md for version 2.6 breaking changes and migration instructions - ([e4a4fda](https://github.com/roadiz/core-bundle-dev-app/commit/e4a4fdafdd6b0b9b74a6ac82e5d68fe69c0ea0f9))
- add frontend instructions ([#100](https://github.com/roadiz/core-bundle-dev-app/issues/100)) - ([c75b390](https://github.com/roadiz/core-bundle-dev-app/commit/c75b390fda46dd83c9767fe33e3e7d98323f6cf8))
- Create SECURITY.md ([#93](https://github.com/roadiz/core-bundle-dev-app/issues/93)) - ([222ef8a](https://github.com/roadiz/core-bundle-dev-app/commit/222ef8aef9a6271201ad228437c92113148f600e))
- Add compose.authentik + update docs and readme ([#70](https://github.com/roadiz/core-bundle-dev-app/issues/70)) - ([782b419](https://github.com/roadiz/core-bundle-dev-app/commit/782b4198698c76218a9726be45a12ed0645d5636))
- Added docs about infra example ([#65](https://github.com/roadiz/core-bundle-dev-app/issues/65)) - ([8ed2192](https://github.com/roadiz/core-bundle-dev-app/commit/8ed219276dc990f10e9a8ef8c1eeeec70e78a180))

### Features

- **(AjaxDocumentAlignment)** Add document alignment template controller - ([2056971](https://github.com/roadiz/core-bundle-dev-app/commit/2056971b2b9961b285d88000ddaee489669eae64))
- **(Api)** [**breaking**] Update API Platform to `^3 || ^4` ([#99](https://github.com/roadiz/core-bundle-dev-app/issues/99)) - ([dc3c1e9](https://github.com/roadiz/core-bundle-dev-app/commit/dc3c1e93d3ace6b4604d28d530b668bd76c916af))
- **(Documents)** [**breaking**] Implement `Comparable` interface for document classes to enable comparison without knowing id - ([e317c8b](https://github.com/roadiz/core-bundle-dev-app/commit/e317c8b0fb0623e4f20f0f748d0ceeafe3d44783))
- **(JoinNodeTypeFieldConfiguration)** Add optional inversedBy and inversed_by fields for relationship configuration - ([a066f60](https://github.com/roadiz/core-bundle-dev-app/commit/a066f60be36816e4d0b49130941f4ce3ecc8821a))
- **(NodeSourceEditPage)** Enhance tab navigation accessibility, improve styling, removed UIKit tabs - ([d814819](https://github.com/roadiz/core-bundle-dev-app/commit/d814819d178693dcfbdfec67a5ccf9f1a332a049))
- **(Rozier)** use Vite dev mode ([#131](https://github.com/roadiz/core-bundle-dev-app/issues/131)) - ([dd0a9e9](https://github.com/roadiz/core-bundle-dev-app/commit/dd0a9e994c9c2ede0475fe7af4979ff427cbd34a))
- **(Rozier)** Replace Axios with Fetch and refactor dependencies - ([4fb457e](https://github.com/roadiz/core-bundle-dev-app/commit/4fb457e63ea6f7358a96c1d3adea351b65606d1e))
- **(RozierBundle)** Moved ColorInput and GenericBulkActions widgets from legacy Rozier to AssetMapper app.js - ([30b015f](https://github.com/roadiz/core-bundle-dev-app/commit/30b015f76c96312f558b58787573c3eceef726c3))
- **(Tag)** Add `order[tagName]` OrderFilter - ([00a59c2](https://github.com/roadiz/core-bundle-dev-app/commit/00a59c2543a38d14ee61e3c7480947284f3c0fd9))
- **(document)** Add original hotspot data to DocumentExplorerItem #153 #152 - ([3c1c040](https://github.com/roadiz/core-bundle-dev-app/commit/3c1c04022aa2ee069284b830bc602cca327f2325))
- **(document)** Add help text for document translation name field - ([607d60e](https://github.com/roadiz/core-bundle-dev-app/commit/607d60eeb07d190fb3cd8e6c7c3fe6bb568d9b73))
- **(document)** Enhance Document processing and validation for hotspots area - ([f2b5027](https://github.com/roadiz/core-bundle-dev-app/commit/f2b50273328d50d3fa54d898b3a98799156e42c0))
- **(documents)** Added hotspot area feature ([#158](https://github.com/roadiz/core-bundle-dev-app/issues/158)) - ([c8aa226](https://github.com/roadiz/core-bundle-dev-app/commit/c8aa226520ae9879d07ec289d4b49740e043a6b5))
- **(security)** Implements UserVoter for backend user access control on its detail, fixed #133 - ([6f2f3fe](https://github.com/roadiz/core-bundle-dev-app/commit/6f2f3feea4a6484a265e3d40754f5aafa051297b))
- **(solr)** Update Solr configuration for cloud support and add initialization commands and event - fix #124 #71 - ([1793e82](https://github.com/roadiz/core-bundle-dev-app/commit/1793e823a621ced685a012cabafa555d9ef9f5f9))
- **(translations)** Moved all translations files to RozierBundle - ([f94de4b](https://github.com/roadiz/core-bundle-dev-app/commit/f94de4b77856d5723ad6bbd60803c98a719cf429))
- **(validator)** Add validation for numeric x and y values in hotspot (allowing 0 value) - ([ab33046](https://github.com/roadiz/core-bundle-dev-app/commit/ab33046dd72ca8bf3fd005efc85f46e04afb9461))
- Update DefaultNodeSourceController to use WebResponse and enhance template rendering - ([b181916](https://github.com/roadiz/core-bundle-dev-app/commit/b1819165d24d9a4c2af3549ad21cb320c1ea0a36))
-  [**breaking**]Make `WebResponseDataTransformerInterface::transform` returns non-nullable `WebResponseInterface` - ([b10537b](https://github.com/roadiz/core-bundle-dev-app/commit/b10537bcd8a4f81f9cf259dfdd8dad353514c8a7))
- Removed too technical Roadiz settings in favor of Symfony configuration parameters - ([1e0e472](https://github.com/roadiz/core-bundle-dev-app/commit/1e0e47299e10c7f203d735edf16917e256702d32))
-  [**breaking**]Upgrade Symfony to version 7.3 ([#154](https://github.com/roadiz/core-bundle-dev-app/issues/154)) - ([483b8dd](https://github.com/roadiz/core-bundle-dev-app/commit/483b8dd00b84252afef4071753c7915874dfd284))
- add document alignment widget ([#137](https://github.com/roadiz/core-bundle-dev-app/issues/137)) - ([350b96d](https://github.com/roadiz/core-bundle-dev-app/commit/350b96d80ef987ec864580fd67b7f6dc766c0082))
- Introduce ContextualizedDocumentInterface and Trait for enhanced document handling in nodes-sources and project-scope relationships - ([0a67288](https://github.com/roadiz/core-bundle-dev-app/commit/0a672888577b90a069720503d1f31cd9e1f758fa))
- Add TagAutocomplete component and integrate it into the filters bar, dropped old jquery-based TagAutocomplete - ([d5eb52b](https://github.com/roadiz/core-bundle-dev-app/commit/d5eb52bc404e8cbee6cbe63fa829d3ce2a538a95))
- Add new "highlighted" NodeTypes property ([#121](https://github.com/roadiz/core-bundle-dev-app/issues/121)) - ([b688e63](https://github.com/roadiz/core-bundle-dev-app/commit/b688e6345527139b8030ee9e9835491019f5d71e))
- Migrate webhooks and nodes_tags UUID columns to native binary type - ([8e9fc17](https://github.com/roadiz/core-bundle-dev-app/commit/8e9fc176d335f5b9ffa4993cbb25e11e3c91bbb9))
-  [**breaking**]Changed `ExplorerItemInterface` and `PersistableInterface` `getId` return type adding `Uuid`. - ([ba4c1a3](https://github.com/roadiz/core-bundle-dev-app/commit/ba4c1a364a6ca47fefc3bff5308fbde50e6d50f1))
-  [**breaking**]Roadiz requires PHP 8.3 min ([#113](https://github.com/roadiz/core-bundle-dev-app/issues/113)) - ([198535b](https://github.com/roadiz/core-bundle-dev-app/commit/198535be8814394fd0f9c031cde9b262cbf5593b))
- Added new NodeTypeField `required` boolean property to make NodesSources properties mandatory ([#108](https://github.com/roadiz/core-bundle-dev-app/issues/108)) - ([6e0ab61](https://github.com/roadiz/core-bundle-dev-app/commit/6e0ab61d11db7c5559c3f84fc7654a358cbc94ce))
- Upgrade Intervention Image to v3 and InterventionRequestBundle to v5 ([#106](https://github.com/roadiz/core-bundle-dev-app/issues/106)) - ([2f1c8a8](https://github.com/roadiz/core-bundle-dev-app/commit/2f1c8a8f8b567c2b16cc75b30d10e614225c1ae0))
-  [**breaking**]Removed deprecated Themes\Rozier\Models\ModelInterface - ([7161a0a](https://github.com/roadiz/core-bundle-dev-app/commit/7161a0a91c583527871aff419f4adfc749214ed5))
-  [**breaking**]Made Archive.php readonly and improve archive endpoints with `output` declaration. - ([b1f99b8](https://github.com/roadiz/core-bundle-dev-app/commit/b1f99b8d75e8838dbc555965ad758daa6f4a4072))
- Changed NodesSourcesDocument form type and widget to handle NodesSourcesDocument DTO ([#89](https://github.com/roadiz/core-bundle-dev-app/issues/89)) - ([a242ba5](https://github.com/roadiz/core-bundle-dev-app/commit/a242ba5a7bb5ef158bb5681301c4272ac0bfcbbe))
- Add debug badge displaying node source ID in edit view - ([6ba9603](https://github.com/roadiz/core-bundle-dev-app/commit/6ba960398f0fa993a1a112a35253f7d131589afc))
- Add image crop alignment into relational table beetween node_sources and documents - ([1225c5e](https://github.com/roadiz/core-bundle-dev-app/commit/1225c5ea765258d6f9be8c4e355a45a8ae3f111e))
-  [**breaking**]Remove JMS serializer ([#43](https://github.com/roadiz/core-bundle-dev-app/issues/43)) - ([baabb7e](https://github.com/roadiz/core-bundle-dev-app/commit/baabb7e16b2465dfadd7e3b4a335656932994d4d))
-  [**breaking**]Removed homePageUrl and getHomePage from NodesSourcesHeadInterface to avoid unnecessary DB queries ([#62](https://github.com/roadiz/core-bundle-dev-app/issues/62)) - ([56d4424](https://github.com/roadiz/core-bundle-dev-app/commit/56d44243add0a38bc05b313d61a4c8b96032f71d))

### Refactor

- **(Lazyload)** Fixed collection after_add method using jquery element - ([d6d244d](https://github.com/roadiz/core-bundle-dev-app/commit/d6d244da1296d88c73ab32c6b7fe35764275f4fb))
- **(MainTrees)** Implement main trees tab navigation component with accessibility improvements - ([3637c67](https://github.com/roadiz/core-bundle-dev-app/commit/3637c672829921b85a8246cfba33f1d5b0637616))
- **(NodeTree)** Removed nodes contextual menu from node-trees, and fetch its content async - ([5abd112](https://github.com/roadiz/core-bundle-dev-app/commit/5abd112149c28786da00a36fe84e7a752ab56b2e))
- **(NodesTreesController)** Replace managerRegistry calls with TranslationRepository for improved clarity and maintainability - ([0a4d89f](https://github.com/roadiz/core-bundle-dev-app/commit/0a4d89f0a91afd4ec951fb7a33edff5a1e6e8d41))
- **(Roles)** Remove Role entities and migrate to string-based roles ([#132](https://github.com/roadiz/core-bundle-dev-app/issues/132)) - ([1aef11f](https://github.com/roadiz/core-bundle-dev-app/commit/1aef11f03d7cb16531873e3560be3939f8ab37b0))
- **(Rozier)** Migrate webpack to vite ([#123](https://github.com/roadiz/core-bundle-dev-app/issues/123)) - ([e5f2105](https://github.com/roadiz/core-bundle-dev-app/commit/e5f210534d4beeab3d769ecfa9f25b8f7c823c69))
- **(Rozier)** Removed Mousetrap JS package - ([cde7395](https://github.com/roadiz/core-bundle-dev-app/commit/cde7395bdc8deb81bb0faedb41c82d1c1d3caf7e))
- **(Rozier)** Simplify SaveButtons logic and integrate Save behaviour in app.js - ([197e977](https://github.com/roadiz/core-bundle-dev-app/commit/197e97727f2460ee517c7b189a565640d03922bd))
- **(Rozier)** Add TagEditPage and FolderAutocomplete custom elements, update related templates and styles - ([141ef26](https://github.com/roadiz/core-bundle-dev-app/commit/141ef262e815cd66d34eec87561b82ce69687365))
- **(Rozier)** Introduce AdminMenuNav custom element and update related styles - ([82c3a7e](https://github.com/roadiz/core-bundle-dev-app/commit/82c3a7e650b8269fc3e642d144edb15d76f8888b))
- **(Rozier)** Add NodeSourceEditPage custom element and update related templates - ([534cbf6](https://github.com/roadiz/core-bundle-dev-app/commit/534cbf62d6ea86e3beb934bec9d7b22f0dcc0abe))
- **(Rozier)** Introduce NodeTreeContextualMenu HTML custom element and remove legacy NodeTreeContextActions references - ([2120f19](https://github.com/roadiz/core-bundle-dev-app/commit/2120f199dd1019ffc85729bbfbfe04f4bc8f492a))
- **(Rozier)** Use native JS CustomEvent to decouple Toast notifications and loader show/hide from Rozier app - ([2955f4b](https://github.com/roadiz/core-bundle-dev-app/commit/2955f4b400f18297dcd595ae1e78acf1115a921b))
- **(Rozier)** Enhance NodeEditSource.js error display logic - ([35b4be5](https://github.com/roadiz/core-bundle-dev-app/commit/35b4be552e47fc2fd9bade260855084856d2413a))
- **(Rozier)** Refactor AbstractAdminController to remove RozierApp extends and improve dependency injection - ([63eab79](https://github.com/roadiz/core-bundle-dev-app/commit/63eab793cdd034c19f3a63f3528017480e2dab36))
- **(Rozier)** Improve Styles and JS files ([#96](https://github.com/roadiz/core-bundle-dev-app/issues/96)) - ([8121161](https://github.com/roadiz/core-bundle-dev-app/commit/8121161e016454a52d5995da27486db2148db984))
- **(Rozier)** Replace form.submit() with form.requestSubmit() for improved form handling - ([756efeb](https://github.com/roadiz/core-bundle-dev-app/commit/756efeb352438768dd308f02d9a5678da0abe93f))
- **(Rozier)** Update references from RozierRoot to RozierConfig for consistency, Fixed querySelector and querySelectorAll for multiple elements, Fixed tree UIKit event with jQuery - ([8e15a4a](https://github.com/roadiz/core-bundle-dev-app/commit/8e15a4af2b304f0d1fd93ad53b6aa5d1e4d85bc6))
- **(Rozier)** Replace LESS variables with CSS custom properties for improved maintainability - ([ccbb17d](https://github.com/roadiz/core-bundle-dev-app/commit/ccbb17d596565ecf30267c8751bde659388edd49))
- **(Rozier)** Update button handling to support multiple save buttons - ([34f29f4](https://github.com/roadiz/core-bundle-dev-app/commit/34f29f4a8b163bb974bfdfd31931eb50a331d918))
- **(Rozier)** Update node parameters with new visibility and status options - ([87a2ef6](https://github.com/roadiz/core-bundle-dev-app/commit/87a2ef6c1b0b07fae68808c6bb52f8d6c9be6062))
- **(Rozier)** Remove bootstrap switch ([#94](https://github.com/roadiz/core-bundle-dev-app/issues/94)) - ([089635d](https://github.com/roadiz/core-bundle-dev-app/commit/089635dab8cd57e3eb099d756b0967553c540895))
- **(RozierBundle)** Moved Mobile behavior into app.js and remove legacy RozierMobile reference - ([b52f846](https://github.com/roadiz/core-bundle-dev-app/commit/b52f846916a6f6a9c7510117c2302ac7ac812f2b))
- **(SearchEngine)** [**breaking**] Use nelmio/solarium-bundle to refactor all Solr services ([#118](https://github.com/roadiz/core-bundle-dev-app/issues/118)) - ([dc8b496](https://github.com/roadiz/core-bundle-dev-app/commit/dc8b496f42ae7ccade8753d0c566f3365bcc1653))
- **(SolrBundle)** Replace logger property with searchEngineLogger in indexer and search handler classes - ([60d980e](https://github.com/roadiz/core-bundle-dev-app/commit/60d980e1563de40d45b6df80fbd3f49cb8a6e38a))
- **(core)** [**breaking**] Introduce CaptchaServiceInterface to make captcha generic and update all related services ([#138](https://github.com/roadiz/core-bundle-dev-app/issues/138)) - ([840c23c](https://github.com/roadiz/core-bundle-dev-app/commit/840c23c24037aeea1b6297dda9f9ef91f8f18ddd))
- **(filesystem)** Replace file_get_contents with Filesystem component for improved file handling - ([6d67b58](https://github.com/roadiz/core-bundle-dev-app/commit/6d67b58f70b40982a45a1f126fdfce6647c74d7d))
- Move NodeStatusGuardListener to EventSubscriber namespace - ([8e70a68](https://github.com/roadiz/core-bundle-dev-app/commit/8e70a683fe1f719511a77e835a221355ce848d93))
- Update voter methods to include Vote parameter and enhance access denial reasons - ([69ddb01](https://github.com/roadiz/core-bundle-dev-app/commit/69ddb016508fb2272100675e013c42ff7e618ae2))
-  [**breaking**]Remove RoadizCompatBundle and moved all PHP from Rozier to RozierBundle ([#161](https://github.com/roadiz/core-bundle-dev-app/issues/161)) - ([9dc4bcc](https://github.com/roadiz/core-bundle-dev-app/commit/9dc4bcc37d7a0f5ca8344a7eae30539888196ab7))
- Replace ManagerRegistry usage with specific repositories in message handlers - ([de70b6a](https://github.com/roadiz/core-bundle-dev-app/commit/de70b6a8ff94284e387358479a8a83c455326cef))
- Removed useless `UpdateDoctrineSchemaMessage` - ([00cdd0c](https://github.com/roadiz/core-bundle-dev-app/commit/00cdd0c2d5f2cc3ec87b75c60cd62433fdc2fe29))
- Replace usages of ManagerRegistry with AllStatusesNodeRepository for node retrieval ([#140](https://github.com/roadiz/core-bundle-dev-app/issues/140)) - ([0a6fe1f](https://github.com/roadiz/core-bundle-dev-app/commit/0a6fe1f0dfd7eef9599cdb3166432fd153ffe612))
-  [**breaking**]Moved `Themes\Rozier\Forms\DataTransformer\TagTransformer` to `RZ\Roadiz\CoreBundle\Form\DataTransformer\TagArrayTransformer` for transforming Tag entities to and from arrays - ([1bb117a](https://github.com/roadiz/core-bundle-dev-app/commit/1bb117a816f641c7c9661ff512c80088c792e5b7))
- Improve accessibility and styling of admin menu and navigation components - ([0c579fd](https://github.com/roadiz/core-bundle-dev-app/commit/0c579fdd4ce7fb4067b87c574e4bac72fd8373fc))
- Moved all EmailManager logic to symfony/notifier Notifications and moved Settings to DotEnv configuration ([#127](https://github.com/roadiz/core-bundle-dev-app/issues/127)) - ([fc1b3d2](https://github.com/roadiz/core-bundle-dev-app/commit/fc1b3d284a0c5f862564f3fb70e9948e1b43dbe3))
- Moved all new custom-element into Vite bundle - ([fd01e75](https://github.com/roadiz/core-bundle-dev-app/commit/fd01e75692a09aa6d644e4b12e7b02b50bbac87d))
- Mark multiple NodesSourcesHead methods as deprecated, suggesting alternatives in CommonContent resource - ([9c04724](https://github.com/roadiz/core-bundle-dev-app/commit/9c047244109dafde9d692680fb426708e80eb8aa))
- Removed AbstractEntity usage in AbstractHuman, Folder, and Node classes - ([9830094](https://github.com/roadiz/core-bundle-dev-app/commit/9830094c0748b3ab5d60345a25123b3ff5c36ad6))
-  [**breaking**]Remove Theme references from routing classes and Url generation - ([d6cb43f](https://github.com/roadiz/core-bundle-dev-app/commit/d6cb43f1034e9d2d344ba16e9866a155ce5615ce))
- Deprecated Abstract entities class in favor of Composition with Traits and Interfaces, use symfony/uid instead of ramsey/uuid - ([b80fa7b](https://github.com/roadiz/core-bundle-dev-app/commit/b80fa7b2e6967f2878adea617a9cee06aabf30db))
- Corrected syntax in animation.js and updated imports in DocumentUploader.js - ([2734d1b](https://github.com/roadiz/core-bundle-dev-app/commit/2734d1ba72725a239728e31ccee495933cbf85cf))
- Removed jQuery whenever possible from Rozier templates - ([1cffc75](https://github.com/roadiz/core-bundle-dev-app/commit/1cffc755be57a354a6a73de62bc25af4456a4a59))

### Styling

- **(Rozier)** Adjust z-index values and refine responsive styling rules. - ([e8bb51e](https://github.com/roadiz/core-bundle-dev-app/commit/e8bb51e78d832d1664fb92c913ad99eb7e11d426))
- **(Rozier)** Refactored tree panel interface and improve menu interactions - ([a804432](https://github.com/roadiz/core-bundle-dev-app/commit/a804432b8f754055ea1496b02e8dd170dabcdc51))
- Refactored mobile style and removed useless `qs` node dependency - ([c71f43b](https://github.com/roadiz/core-bundle-dev-app/commit/c71f43bc1fe03303126ac015e8b4344bb236f983))

### Testing

- **(Document)** Add alternative text handling for images in rendering - ([e68f4e5](https://github.com/roadiz/core-bundle-dev-app/commit/e68f4e5e4f007b4119fef11b03742bcea06f3b7e))
- **(NSMock)** Remove unnecessary persist() calls for many-to-many relationship handling - ([c3133c5](https://github.com/roadiz/core-bundle-dev-app/commit/c3133c54514e84a90475e351220341f10bc28070))
- Fixed NS mocks - ([15d8d02](https://github.com/roadiz/core-bundle-dev-app/commit/15d8d028eebab23a6f377936d8e5441c28b5671b))

## [2.5.32](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.31...v2.5.32) - 2025-08-04

### Bug Fixes

- Ensure that every node nodes-sources publishedAt is set to now() when a node is published. - ([7344bc2](https://github.com/roadiz/core-bundle-dev-app/commit/7344bc287b7a9cffa0b2545258c82c342b9270d7))

## [2.5.31](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.30...v2.5.31) - 2025-07-21

### Refactor

- Add backward compatibility for old recaptcha configuration and deprecate old parameters - ([52e5881](https://github.com/roadiz/core-bundle-dev-app/commit/52e58812315618dae60ba72e8a21cb5314782543))

## [2.5.30](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.29...v2.5.30) - 2025-07-21

### ⚠ Breaking changes

- [Backported] Introduce CaptchaServiceInterface to make captcha generic and update all related services ([#138](https://github.com/roadiz/core-bundle-dev-app/issues/138))

### Refactor

- **(core)** [**breaking**] [Backported] Introduce CaptchaServiceInterface to make captcha generic and update all related services ([#138](https://github.com/roadiz/core-bundle-dev-app/issues/138)) - ([b07108e](https://github.com/roadiz/core-bundle-dev-app/commit/b07108e59f14d020d0ef6209ad545d50f8b98e52))

## [2.5.29](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.28...v2.5.29) - 2025-07-17

### Bug Fixes

- Replace usages of ManagerRegistry with AllStatusesNodeRepository for node retrieval ([#140](https://github.com/roadiz/core-bundle-dev-app/issues/140)) - ([c82065f](https://github.com/roadiz/core-bundle-dev-app/commit/c82065f0fbd367653057ac74fafdada81b0c2d0b))

## [2.5.28](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.27...v2.5.28) - 2025-07-04

### Bug Fixes

- **(Rozier)** Add locale support to Nodes drawer widgets - ([7554ce3](https://github.com/roadiz/core-bundle-dev-app/commit/7554ce3422437c82bc50426b5c3f83638d63e31e))

## [2.5.27](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.26...v2.5.27) - 2025-06-30

### Bug Fixes

- **(Document)** Update getAlternativeText method to return null for decorative images - ([fdcf499](https://github.com/roadiz/core-bundle-dev-app/commit/fdcf49921de3514bf8900486382f722bcde80ccf))

### Testing

- **(Document)** Add alternative text handling for images in rendering - ([f5978ff](https://github.com/roadiz/core-bundle-dev-app/commit/f5978ff8477676dad87b1ae59d5e0949c14d3afe))

## [2.5.26](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.25...v2.5.26) - 2025-06-27

### Bug Fixes

- **(AjaxNodesExplorerController)** Improve nodeTypes handling by allowing comma-separated values - ([9b03698](https://github.com/roadiz/core-bundle-dev-app/commit/9b03698d25a5b2a9cb51276673232032c283766b))

## [2.5.25](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.24...v2.5.25) - 2025-06-26

### Bug Fixes

- **(NodeRepository)** Prevent DTO duplication by adding groupBy clause in query - ([7ca184b](https://github.com/roadiz/core-bundle-dev-app/commit/7ca184b833211c5016bb72be64c0f1b053fafcfe))

## [2.5.24](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.23...v2.5.24) - 2025-06-26

### Bug Fixes

- **(StatusAwareRepository)** Deprecate `StatusAwareRepository` because it is stateful and may lead to security issue used as a service. Added AllStatusXXX and NotPublishedXXX repositories to separate services. - ([84f1044](https://github.com/roadiz/core-bundle-dev-app/commit/84f10448c1158d3dfedc06d905e192863bfe51e4))

## [2.5.23](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.22...v2.5.23) - 2025-06-13

### Bug Fixes

- **(EntityGenerator)** Fixed proxied many-to-many relationship removing unnecessary persist() and use getProxiedVarName method - ([d1b76e2](https://github.com/roadiz/core-bundle-dev-app/commit/d1b76e2b60aa675fdbd9dd8ff51079fb53896145))

## [2.5.22](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.21...v2.5.22) - 2025-06-11

### Bug Fixes

- **(CustomForm)** Fixed translation key - ([0e2f26e](https://github.com/roadiz/core-bundle-dev-app/commit/0e2f26e37a891830e6583472c4954ac01ee622b6))

## [2.5.21](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.20...v2.5.21) - 2025-06-11

### Bug Fixes

- **(CustomForm)** Use Batch processing to iterate on large custom-form answer list - ([3cfb6f7](https://github.com/roadiz/core-bundle-dev-app/commit/3cfb6f7b3a0b4b46b54e184a539772a944494186))
- **(CustomForm)** Unused use statement - ([e2c2503](https://github.com/roadiz/core-bundle-dev-app/commit/e2c2503c1bf7e66ce3dae2c4d4c2035068f40a44))
- **(CustomForm)** Display custom-form answer count instead of field count - ([5de1f02](https://github.com/roadiz/core-bundle-dev-app/commit/5de1f02a172dbee5b721c0db01fc5f594fff46ba))

## [2.5.20](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.19...v2.5.20) - 2025-06-06

### Bug Fixes

- **(FieldType)** Update searchableTypes to return FieldType constants directly - ([58d1c33](https://github.com/roadiz/core-bundle-dev-app/commit/58d1c331be47785a88e8bc4938c4c4b8f8714382))

## [2.5.19](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.18...v2.5.19) - 2025-06-05

### Bug Fixes

- **(Api)** Do not expose Get Operation on non-reachable node-types ([#116](https://github.com/roadiz/core-bundle-dev-app/issues/116)), removed Graphql - ([9097387](https://github.com/roadiz/core-bundle-dev-app/commit/9097387ea43425cfe4b1a0b752f65ee74e515187))

## [2.5.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.17...v2.5.18) - 2025-06-05

### Documentation

- Upgraded WebResponse documentation - ([3caefbe](https://github.com/roadiz/core-bundle-dev-app/commit/3caefbe4ddfecd6e09ce54285888381a49996f7f))

## [2.5.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.16...v2.5.17) - 2025-05-28

### Bug Fixes

- Removed checks on optional NodesCustomForms.php and NodesSourcesDocuments.php constructor field argument - ([e11ecaa](https://github.com/roadiz/core-bundle-dev-app/commit/e11ecaa6d6a4ffa88d1f65b0adf8b54887fecf41))

## [2.5.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.15...v2.5.16) - 2025-05-15

### Bug Fixes

- Fixed redirection hash map cache and LocaleSubscriber.php with null `_route`. - ([078ae62](https://github.com/roadiz/core-bundle-dev-app/commit/078ae628cf8f221433ab058f6235d35f4302a0ff))

## [2.5.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.14...v2.5.15) - 2025-05-15

### Features

- Add a configurable external help URL for back-office: `helpExternalUrl` - ([14686ec](https://github.com/roadiz/core-bundle-dev-app/commit/14686ec7090c38d712fed12619e5a2ed49232162))

## [2.5.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.13...v2.5.14) - 2025-05-14

### Bug Fixes

- Handle single string input for nodeTypes request - ([f27fcdc](https://github.com/roadiz/core-bundle-dev-app/commit/f27fcdc5e0166b26dfdbc4ae57e7e03cb2809ac6))

## [2.5.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.12...v2.5.13) - 2025-05-12

### Bug Fixes

- Fixed wrong condition on TagsController.php - ([cb11a38](https://github.com/roadiz/core-bundle-dev-app/commit/cb11a38e2a5ee1a9cfbc420d207176b6b37fcb48))

## [2.5.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.11...v2.5.12) - 2025-05-09

### Bug Fixes

- Improve YouTube embed handling and add error logging - fixes #90 - ([e18eac2](https://github.com/roadiz/core-bundle-dev-app/commit/e18eac2185a6280db954b6c5a085709a82b0cc4b))

## [2.5.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.10...v2.5.11) - 2025-04-29

### Features

- Add Apple Podcast embed integration and fix platform icons - ([8c05733](https://github.com/roadiz/core-bundle-dev-app/commit/8c057339e25e59d8259e10723d410d8cad856e50))

## [2.5.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.9...v2.5.10) - 2025-04-28

### Styling

- **(Rozier)** Refactor document styles and optimize transitions. - ([6ecfe16](https://github.com/roadiz/core-bundle-dev-app/commit/6ecfe164463cee08919a7c117e0c62639b4b4209))

## [2.5.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.8...v2.5.9) - 2025-04-28

### Bug Fixes

- Enable correct linking to node type fields based on user roles ([#85](https://github.com/roadiz/core-bundle-dev-app/issues/85)) - ([f85d4ff](https://github.com/roadiz/core-bundle-dev-app/commit/f85d4ffa710092d96b4a9291378119d31cf97b85))

### Documentation

- Fix and update serialization group descriptions - ([182fef2](https://github.com/roadiz/core-bundle-dev-app/commit/182fef250da9c66621c75411104f4a67416fd178))

## [2.5.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.7...v2.5.8) - 2025-04-17

### Bug Fixes

- Fixed TranstypeType.php and grouped NodeTypesType.php choices by reachable or not - ([18dbafb](https://github.com/roadiz/core-bundle-dev-app/commit/18dbafbc6a07808e9b8c6228174ffd6f5152700a))

## [2.5.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.6...v2.5.7) - 2025-04-16

### Features

- Added new NodesTagsFilter to enhance tag filtering and security against nodes - ([3e37e96](https://github.com/roadiz/core-bundle-dev-app/commit/3e37e96d0e202cc4e45aec92c3f26c6530d246a4))

## [2.5.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.5...v2.5.6) - 2025-04-16

### Bug Fixes

- Update generation of node source multiple-choice fields ([#82](https://github.com/roadiz/core-bundle-dev-app/issues/82)) - ([351bc53](https://github.com/roadiz/core-bundle-dev-app/commit/351bc5322a9e6050171164eaa6b85b1275c6a53a))

## [2.5.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.4...v2.5.5) - 2025-04-15

### Bug Fixes

- Fixed NodeTypesController default ordering ([#81](https://github.com/roadiz/core-bundle-dev-app/issues/81)) - ([437de9a](https://github.com/roadiz/core-bundle-dev-app/commit/437de9a558aab04f8b4ec99757b6adcca965c605))

## [2.5.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.3...v2.5.4) - 2025-04-14

### Bug Fixes

- Add validation on nodeTypeName and nodetype file-name ([#80](https://github.com/roadiz/core-bundle-dev-app/issues/80)) - ([4565995](https://github.com/roadiz/core-bundle-dev-app/commit/45659952d6ec85de75e5dc787f33d48e5dbd7587))
- Fixed NodeTagsController without default translation ([#76](https://github.com/roadiz/core-bundle-dev-app/issues/76)) - ([8c8bf56](https://github.com/roadiz/core-bundle-dev-app/commit/8c8bf5644a97094d062b86dc7eb77b13ff938e5d))
- Add sort direction ASC or DESC in nodeType list ([#79](https://github.com/roadiz/core-bundle-dev-app/issues/79)) - ([41ae0ca](https://github.com/roadiz/core-bundle-dev-app/commit/41ae0ca98403bdfcbf08ff1859892fcceffdcbd9))

## [2.5.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.2...v2.5.3) - 2025-04-11

### Bug Fixes

- Ensure Breadcrumb items, Solr Result items and Realms are indexed arrays - ([0af705e](https://github.com/roadiz/core-bundle-dev-app/commit/0af705ebc45d26268936bd4f635b4cb3738c4e1a))

## [2.5.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.1...v2.5.2) - 2025-03-23

### Bug Fixes

- Do not class alias `RZ\Roadiz\Core\AbstractEntities\AbstractField` is already exists - ([d4e25e2](https://github.com/roadiz/core-bundle-dev-app/commit/d4e25e2b6fc291fc9707a494566e6463d4a174b7))

## [2.5.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.5.0...v2.5.1) - 2025-03-13

### Bug Fixes

- Fixed ArchiveFilter with invalid filter values - ([61e7aff](https://github.com/roadiz/core-bundle-dev-app/commit/61e7affbe46fd66ff5934d71591d8487102b4ffa))

## [2.5.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.18...v2.5.0) - 2025-03-11

### ⚠ Breaking changes

- Moved `RZ\Roadiz\Core\AbstractEntities\AbstractField` to `RZ\Roadiz\CoreBundle\Entity\AbstractField`
- Make sure to tag your ExplorerProviderInterface services with `roadiz.explorer_provider`
- Removed useless User `phone`, `job` and `birthday` properties and DB columns

### Bug Fixes

- Added LoginSuccessEventSubscriber to log user login to any firewall - ([bea7421](https://github.com/roadiz/core-bundle-dev-app/commit/bea742149129b7e307ae835c8bf7f6e04e066c0d))
- Fixed image downscaler and document-factory with raw file checksum ([#58](https://github.com/roadiz/core-bundle-dev-app/issues/58)) - ([e377402](https://github.com/roadiz/core-bundle-dev-app/commit/e377402c6dcfdf2cbe6bc1952333a12e4406287b))
- Do not declare an Entity contructor final for Doctrine Proxy - ([400872d](https://github.com/roadiz/core-bundle-dev-app/commit/400872dcf0b949d38ef09d945941d39437ea6280))

### CI/CD

- **(Documentation)** cache-dependency-path - ([b229936](https://github.com/roadiz/core-bundle-dev-app/commit/b22993662280d69eb88988a8840d40f8460d7a1b))
- **(Documentation)** working-directory: docs - ([deb13e6](https://github.com/roadiz/core-bundle-dev-app/commit/deb13e635a42a43cef9c2c87169ca9d07a72c83d))
- **(Documentation)** Workflow - ([66e6a7f](https://github.com/roadiz/core-bundle-dev-app/commit/66e6a7f3838fdefe84e2354c19830e28a3469135))

### Documentation

- Add instruction to upgrade roadiz from 2.4 to 2.5 ([#63](https://github.com/roadiz/core-bundle-dev-app/issues/63)) - ([327e771](https://github.com/roadiz/core-bundle-dev-app/commit/327e77108681d41576969412154b7a1cc23b0919))
- Feature/documentation improvement ([#61](https://github.com/roadiz/core-bundle-dev-app/issues/61)) - ([14a6036](https://github.com/roadiz/core-bundle-dev-app/commit/14a6036020bc07590297f1ea3ee3d5de33344e1b))
- UPGRADE.md - ([e3df178](https://github.com/roadiz/core-bundle-dev-app/commit/e3df178345b6bea610828935892cc8c2bb34ba35))
- Fixed UPGRADE.md - ([24633df](https://github.com/roadiz/core-bundle-dev-app/commit/24633dfa51909350b2a99a84fd05db8ee4b44835))

### Features

- **(Documentation)** Moved Roadiz docs to github pages and vitepress stack ([#52](https://github.com/roadiz/core-bundle-dev-app/issues/52)) - ([f24acf1](https://github.com/roadiz/core-bundle-dev-app/commit/f24acf1c4c8024b13172556ed0b2f8d5c1c4fc75))
- **(Documents)** New `document_raw_relative_path` serialization group to add `rawRelativePath` to Documents - ([a282009](https://github.com/roadiz/core-bundle-dev-app/commit/a282009688c210adfe823862b8d03dca21318c84))
- **(Documents)** Reduced document folder column length, use microtime to ensure folder uniqueness, refactored document utils - ([d84f564](https://github.com/roadiz/core-bundle-dev-app/commit/d84f564d55a8969bcedc3d90e283681acf17cd8f))
- **(Node-type decorators)** Improved UI and missing translations - ([c586a86](https://github.com/roadiz/core-bundle-dev-app/commit/c586a86653dd16fe43aa1335f344aece9572d008))
-  [**breaking**]Moved `RZ\Roadiz\Core\AbstractEntities\AbstractField` to `RZ\Roadiz\CoreBundle\Entity\AbstractField` - ([82c8ff2](https://github.com/roadiz/core-bundle-dev-app/commit/82c8ff222983ab58b134f14e86d3002f98c5539b))
-  [**breaking**]Added new `ExplorerProviderLocator` to provide `roadiz.explorer_provider` tagged service and avoid injecting Container. - ([5c4b833](https://github.com/roadiz/core-bundle-dev-app/commit/5c4b83340e86de68686a4f5b82389e36447715f3))
- Added new EntityListManagerFactoryInterface to deprecate `RozierApp` controller superclass. - ([e8c56d0](https://github.com/roadiz/core-bundle-dev-app/commit/e8c56d09c0c2abea755da4343faf7d647dcea451))
- Added new EntityListManagerFactoryInterface to deprecated RozierApp controller superclass. - ([4ac50b3](https://github.com/roadiz/core-bundle-dev-app/commit/4ac50b3b3a29249183b22f5d4cd9bfded6bd1ca7))
- Added new `TagGroup` API filter for Node and NodesSources. - ([0ec6aaa](https://github.com/roadiz/core-bundle-dev-app/commit/0ec6aaa0b0bb02e9d404e63c958a6aecbe61ed6d))
-  [**breaking**]Removed useless User `phone`, `job` and `birthday` properties and DB columns - ([2f410bb](https://github.com/roadiz/core-bundle-dev-app/commit/2f410bb4c69e0cd3ee4de2e12d99d32e8f3b143b))
- Make non-structural NodeType information administrable - ([7cd6958](https://github.com/roadiz/core-bundle-dev-app/commit/7cd695875b1ad03a17bb7f9decb432e5eb78a526))

## [2.4.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.17...v2.4.18) - 2025-02-25

### Bug Fixes

- Fix CustomForm nullable setters - ([b44a259](https://github.com/roadiz/core-bundle-dev-app/commit/b44a2592ca84ae3e1d4c53534f1e6dd360f11b81))

## [2.4.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.16...v2.4.17) - 2025-02-21

### ⚠ Breaking changes

- Removed TagsImporter and deprecate JMS ObjectContructors
- Setting export and import features use Symfony Serializer instead of JMS.
- Moved CustomFormField, Setting and NodeTypeField `type` property to `FieldType` enum
- Removed User `facebookName` useless property
- Removed useless NodesSourcesRepository `findBySearchQueryAndTranslation`, `findByTextQuery`, `findByLatestUpdated`, `findParent` and NodeSourceApi `searchBy` methods.

### Bug Fixes

- **(Rozier)** Linked types must be NodeType entities, not only strings, to expose name and displayName to ajax responses - ([38d36b4](https://github.com/roadiz/core-bundle-dev-app/commit/38d36b4c8d4e66cd8a6ae1f287c748ebc197852f))
- Added `roadiz_core.useEmailReplyTo` configuration to disable Emails ReplyTo header when SMTP does not support it. - ([402fee5](https://github.com/roadiz/core-bundle-dev-app/commit/402fee59a22fc7d4c14820120befbf7df5900ec1))
- Fixed NodesType form-type with embedded data-transformer - ([5d064f6](https://github.com/roadiz/core-bundle-dev-app/commit/5d064f6c1992fe74d63abd34bbf4eb3311f0414a))
- Fixed Solr search-handler with `nodeTypeName` - ([458ef44](https://github.com/roadiz/core-bundle-dev-app/commit/458ef44283e06520c8418933c1242ea0d9bec127))
- CustomFormField default values must remain comma-separated for simplicity. - ([de0f528](https://github.com/roadiz/core-bundle-dev-app/commit/de0f528a6361e4060c0cecf42d5acc60d57fb4f6))

### Features

-  [**breaking**]Removed TagsImporter and deprecate JMS ObjectContructors - ([4349c72](https://github.com/roadiz/core-bundle-dev-app/commit/4349c7264d4524a9fb986a619e94b63ed64cf420))
- Rewrote Attribute and AttributeGroup importers with Symfony Serializer instead of JMS - ([a62a48b](https://github.com/roadiz/core-bundle-dev-app/commit/a62a48b8144aa96ade8c0b1247989721d5ba4526))
- Rewrote Groups and Roles importer with Symfony Serializer instead of JMS - ([1d2f3fe](https://github.com/roadiz/core-bundle-dev-app/commit/1d2f3fe409797bd8309b2197da7307d09e479024))
- Removed useless NodeTypesImporter.php - ([a8603b0](https://github.com/roadiz/core-bundle-dev-app/commit/a8603b069c6eae1927d5331a2c22c97f8ea7620e))
-  [**breaking**]Setting export and import features use Symfony Serializer instead of JMS. - ([c51cb6e](https://github.com/roadiz/core-bundle-dev-app/commit/c51cb6e7f75f05fe17e96e352249afac156e51df))
-  [**breaking**]Moved CustomFormField, Setting and NodeTypeField `type` property to `FieldType` enum - ([206d20d](https://github.com/roadiz/core-bundle-dev-app/commit/206d20d05a4d13781597dd042c3df06da17e0ea9))
-  [**breaking**]Removed User `facebookName` useless property - ([2fd5f82](https://github.com/roadiz/core-bundle-dev-app/commit/2fd5f82268b6c40c7c2e03b602df3fa75ce8b0d8))
-  [**breaking**]Removed useless NodesSourcesRepository `findBySearchQueryAndTranslation`, `findByTextQuery`, `findByLatestUpdated`, `findParent` and NodeSourceApi `searchBy` methods. - ([43f5509](https://github.com/roadiz/core-bundle-dev-app/commit/43f5509656b053b8ea35a9543dabbbfb70036610))

## [2.4.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.15...v2.4.16) - 2025-02-17

### Bug Fixes

- **(Rozier)** Generate ordered query-string arrays to prevent Varnish to sort `ids` arbitrarily - ([9c1b0cb](https://github.com/roadiz/core-bundle-dev-app/commit/9c1b0cb67ecd23e5ce9637344f88561c14912615))
- Fix user creation command ([#47](https://github.com/roadiz/core-bundle-dev-app/issues/47)) - ([8f4a634](https://github.com/roadiz/core-bundle-dev-app/commit/8f4a634784d71a3dae011114585763acb6a24ecb))

## [2.4.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.14...v2.4.15) - 2025-02-17

### ⚠ Breaking changes

- Removed deprecated methods about NodeType JSON file generation and import
- Remove node-type and node-type fields tables ([#40](https://github.com/roadiz/core-bundle-dev-app/issues/40))

### Bug Fixes

- **(RozierBundle)** Added configurable csv_encoder_options - ([ebb7fab](https://github.com/roadiz/core-bundle-dev-app/commit/ebb7fab7d9c462a69a7b10769bed1ea3eb86308c))

### Features

-  [**breaking**]Removed deprecated methods about NodeType JSON file generation and import - ([3b49491](https://github.com/roadiz/core-bundle-dev-app/commit/3b49491d20074cf1fe5a82f8073dfc84c117cb5d))
- Remove @deprecated NodeType related code ([#46](https://github.com/roadiz/core-bundle-dev-app/issues/46)) - ([9004830](https://github.com/roadiz/core-bundle-dev-app/commit/90048308690ac39553673a44b619524e42160c73))
-  [**breaking**]Remove node-type and node-type fields tables ([#40](https://github.com/roadiz/core-bundle-dev-app/issues/40)) - ([f40fd74](https://github.com/roadiz/core-bundle-dev-app/commit/f40fd7405d4397df2bb25418097f227518a37359))

## [2.4.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.13...v2.4.14) - 2025-02-13

### Bug Fixes

- Fixes NodeTranstyper which do not copy all NodesSources data and fixed null publishedAt - ([c53d0ba](https://github.com/roadiz/core-bundle-dev-app/commit/c53d0ba94617dd6f295380c0c67337613d4f7eef))

## [2.4.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.12...v2.4.13) - 2025-02-12

### Bug Fixes

- Fixed WebResponse API operation to respect Node user-defined TTL - ([943d502](https://github.com/roadiz/core-bundle-dev-app/commit/943d5024b0314210d7a794d0e59de8738ebfe66d))

## [2.4.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.11...v2.4.12) - 2025-02-12

### Bug Fixes

- Enforce NodesSources are filtered out when their publishedAt is future and no preview - ([80160a6](https://github.com/roadiz/core-bundle-dev-app/commit/80160a62051db8cff9892ba347d975f07e97c7a3))

## [2.4.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.10...v2.4.11) - 2025-02-10

### Bug Fixes

- Migrate all Node-type related TreeWalker definition from NodeSourceApi to QueryBuilder and NodeTypes bag - ([4360a6f](https://github.com/roadiz/core-bundle-dev-app/commit/4360a6f5097fcefb5945e4a4a0b01967efb82750))

### Documentation

- Added new UPGRADE.md to describe only breaking changes - ([3ef5323](https://github.com/roadiz/core-bundle-dev-app/commit/3ef5323518e45281c4c322db4b860c1cac7c7e3d))

### Features

- Backport command for exporting node types from the database to yaml files - ([2a5dfc0](https://github.com/roadiz/core-bundle-dev-app/commit/2a5dfc085202a306e1989a139d819d2a9cefeccb))
- Filter node references by their defaultValued node-types ([#42](https://github.com/roadiz/core-bundle-dev-app/issues/42)) - ([2afcf4c](https://github.com/roadiz/core-bundle-dev-app/commit/2afcf4c639640c45c83364a48fc9c359423417de))

## [2.4.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.9...v2.4.10) - 2025-02-10

### ⚠ Breaking changes

- Added 2 new API filter to replace node-type entities: `reachable` and `publishable`

### Bug Fixes

- Migrate all Node-type related TreeWalker definition from NodeSourceApi to QueryBuilder and NodeTypes bag - ([5cf1101](https://github.com/roadiz/core-bundle-dev-app/commit/5cf11013c6e4000d9fc796fe47d0070af15f5840))
- Remove last NodeTypeId use - ([bd99c22](https://github.com/roadiz/core-bundle-dev-app/commit/bd99c2261b4609cd108b07087b532ddab4019233))
- fix NodeExplorer - ([67a21fd](https://github.com/roadiz/core-bundle-dev-app/commit/67a21fd6675458f56dd1eb4474d6621a7ee28013))

### Features

- Respect `document.imageCropAlignment` for backoffice image thumbnails - ([2bc50ed](https://github.com/roadiz/core-bundle-dev-app/commit/2bc50ed0ca0b8f3d3d74c4c17dd817063ffdb7ba))
-  [**breaking**]Added 2 new API filter to replace node-type entities: `reachable` and `publishable` - ([cf0cdb4](https://github.com/roadiz/core-bundle-dev-app/commit/cf0cdb4b32dc0d3411e9f22c96f984dfa9e9bb7c))
- Co-authored-by: Ambroise Maupate <ambroise@rezo-zero.com> - ([373fd1f](https://github.com/roadiz/core-bundle-dev-app/commit/373fd1fd4079cc4e4ba43688a45bd0bacca1965f))

### Performance

- Rewrote MultiTypeChildrenDefinition using isInstanceOf for node-types - ([80ffbb0](https://github.com/roadiz/core-bundle-dev-app/commit/80ffbb0ede642e6ebb05417cc4739424c8366bd0))

## [2.4.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.8...v2.4.9) - 2025-01-28

### Bug Fixes

- Increased minimum password length to 12 chars (CNIL) - ([571ebd8](https://github.com/roadiz/core-bundle-dev-app/commit/571ebd8cdf855d35b06e7ba0a91fdb0a581bc098))

## [2.4.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.7...v2.4.8) - 2025-01-28

### Bug Fixes

- Fixed serialized property conflict between `isThumbnail` and `thumbnail` - ([e9e4cc3](https://github.com/roadiz/core-bundle-dev-app/commit/e9e4cc3f210cbcaea624f27bb14be616f6b2070c))

### Features

- Optimize dynamic nodes-sources path resolver ([#35](https://github.com/roadiz/core-bundle-dev-app/issues/35)) - ([0020b0b](https://github.com/roadiz/core-bundle-dev-app/commit/0020b0bfd87f74ca01a098c28f70292a8365fa76))
- Removed NodeTypeRepository usage ([#34](https://github.com/roadiz/core-bundle-dev-app/issues/34)) - ([94573ef](https://github.com/roadiz/core-bundle-dev-app/commit/94573efb1dadb2439eb2663678feaf75139ac419))

## [2.4.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.6...v2.4.7) - 2025-01-16

### Features

- Added new `ExplorerEntityListEvent` dispatched on all AjaxExplorer controllers when they use EntityListManager to allow overriding - ([d475cb6](https://github.com/roadiz/core-bundle-dev-app/commit/d475cb645489673192467542c78a7b1fd72239b1))

## [2.4.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.5...v2.4.6) - 2025-01-15

### Bug Fixes

- **(Rozier)** Fixed NodeTypeExplorerItem and VueJs drawer-container logic - ([cc9dd19](https://github.com/roadiz/core-bundle-dev-app/commit/cc9dd19e450b3e6b052b9d5aa8209f03cb92f61b))
- **(Rozier)** Fixed quick tag creation button in TagExplorer - ([e38b19a](https://github.com/roadiz/core-bundle-dev-app/commit/e38b19a60f5b8f53c631577038689851d27c2179))

## [2.4.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.4...v2.4.5) - 2025-01-14

### Bug Fixes

- **(CoreBundle)** Fixed Solr and Cloudflare invalidation configuration if not provided - ([4bc26fe](https://github.com/roadiz/core-bundle-dev-app/commit/4bc26feba0400bde0d171bd3500671bb2671bb08))

## [2.4.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.3...v2.4.4) - 2025-01-10

### Bug Fixes

- Test Migrations database platform against their classnames - ([2590a4b](https://github.com/roadiz/core-bundle-dev-app/commit/2590a4bb2662e5ae962fb2d8e2f4722b56e83052))
- Do not use NonSqlReservedWord constraint on NodeType names, it is too strict - ([efe08c1](https://github.com/roadiz/core-bundle-dev-app/commit/efe08c157e5509981e945ff3d0b6468cc1363fda))

## [2.4.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.2...v2.4.3) - 2024-12-19

### Bug Fixes

- Keep only fully translated languages - ([b661641](https://github.com/roadiz/core-bundle-dev-app/commit/b661641a33a51dc9a1e56f29e7e39328356dcfce))

### Features

- Added new NodeTypeField.php `normalizationContext` to alter normalization groups per field basis ([#29](https://github.com/roadiz/core-bundle-dev-app/issues/29)) - ([39448bd](https://github.com/roadiz/core-bundle-dev-app/commit/39448bdc690aa6c46775c58e5da803fb06364d0b))

## [2.4.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.1...v2.4.2) - 2024-12-11

### Bug Fixes

- Testing if BO search result item thumbnails have url - ([2268215](https://github.com/roadiz/core-bundle-dev-app/commit/22682151fd30d7553ffe2f6b1bdc9e016bc6d459))

## [2.4.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.4.0...v2.4.1) - 2024-12-11

### Bug Fixes

- Fixed back-office quick search using ExplorerItemFactory to support other data than NodesSources - ([26f540c](https://github.com/roadiz/core-bundle-dev-app/commit/26f540cdeaef4578b5bd8df3d54c96fd52fae654))

## [2.4.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.31...v2.4.0) - 2024-12-06

### ⚠ Breaking changes

- Delete Controller::findTranslationForLocale, Controller::renderJson, Controller::denyResourceExceptForFormats, Controller::getHandlerFactory, Controller::getPreviewResolver methods
- Delete deprecated AppController::makeResponseCachable
- Removed sensio/framework-extra-bundle, upgraded sentry/sentry-symfony and doctrine/annotations
- Upgraded rollerworks/password-strength-bundle, removed Top500Provider.php
- AbstractAjaxController requires a Symfony Serializer interface instead of JMS Serializer
- Removed Embed finder for Twitch (they disabled OEmbed on their API)
- All AbstractEmbedFinder sub-classes require HttpClientInterface, dropped GuzzleRequestMessage, changed HttpRequestMessageInterface
- Changed WebResponseDataTransformerInterface transform signature to allow passing an existing WebResponseInterface
- Deprecated.php aliases has been removed make sure you use the latest Roadiz namespaces

### Bug Fixes

- Missing generate:api-resources command execution in `app:migrate` - ([5ec4ee0](https://github.com/roadiz/core-bundle-dev-app/commit/5ec4ee0bb0634d25d91de896f4340d923cb4bc9f))
- Fixed early access of AbstractEmbedFinder::$feed - ([676ff55](https://github.com/roadiz/core-bundle-dev-app/commit/676ff55371201429fecc300835182789f1e1246e))
- Do not generate random IDs for virtual api resources - ([af5196e](https://github.com/roadiz/core-bundle-dev-app/commit/af5196e729abc956374fb4dc5ab30eba67282806))

### CI/CD

- Use multi-staged Dockerfile for all development docker compose environment - ([2def123](https://github.com/roadiz/core-bundle-dev-app/commit/2def123df77cf5be95239d25b335eefe7aeb455d))

### Documentation

- Updated Bruno - ([6592297](https://github.com/roadiz/core-bundle-dev-app/commit/65922978aa6b158627df4e262b65c38a3fce9914))

### Features

- Add config in `compose.override.yml.dist` for use MariaDB instead of Mysql - ([b45f1db](https://github.com/roadiz/core-bundle-dev-app/commit/b45f1db77cf9db247a82c4f13dc8d39e38d3a9af))
- Added frankenphp ([#25](https://github.com/roadiz/core-bundle-dev-app/issues/25)) - ([31cc3a1](https://github.com/roadiz/core-bundle-dev-app/commit/31cc3a141c9d0411bb7ea317d6d3a0474bb2e507))
- Migrate Node::status to NodeStatus enum, reduced int to smallint when possible - ([f1efd31](https://github.com/roadiz/core-bundle-dev-app/commit/f1efd313109915b42defb1e039755a94a19c2908))
- Use roadiz/random interfaces and declare them as services - ([4a9b073](https://github.com/roadiz/core-bundle-dev-app/commit/4a9b073777f3113214f8b41c5ec66fbdf1deaa9b))
- Upgraded doctrine/orm to 2.20 - ([69b1ffc](https://github.com/roadiz/core-bundle-dev-app/commit/69b1ffc3fcd0d1d59ad68599c0b5c23222afb256))
-  [**breaking**]Removed sensio/framework-extra-bundle, upgraded sentry/sentry-symfony and doctrine/annotations - ([96c9f87](https://github.com/roadiz/core-bundle-dev-app/commit/96c9f87dbe05d02fc6bd20965c2e8a90642246bf))
-  [**breaking**]Upgraded rollerworks/password-strength-bundle, removed Top500Provider.php - ([797aa4f](https://github.com/roadiz/core-bundle-dev-app/commit/797aa4f9f8bbc01658610aa7ba67cfbf700d71de))
-  [**breaking**]Removed JMS Serializer annotation, AbstractAjaxController requires a Symfony Serializer interface - ([0bafe06](https://github.com/roadiz/core-bundle-dev-app/commit/0bafe06e69734654b8ca2a6366501098d269df55))
-  [**breaking**]Removed Embed finder for Twitch (they disabled OEmbed on their API) - ([ad4e807](https://github.com/roadiz/core-bundle-dev-app/commit/ad4e8074e254fc0787f7935d13b1bba416b91998))
-  [**breaking**]Removed Guzzle dependencies in favor of Symfony Http Client - ([9a4c47b](https://github.com/roadiz/core-bundle-dev-app/commit/9a4c47bfbc17e9419316b14d79e563f6f4e7c5da))
-  [**breaking**]Changed WebResponseDataTransformerInterface transform signature to allow passing an existing WebResponseInterface - ([235bd7f](https://github.com/roadiz/core-bundle-dev-app/commit/235bd7f90261981c2a431c2585316ce1ee90b0ac))
-  [**breaking**]Removed deprecated.php aliases for old Roadiz v1 classes - ([128c530](https://github.com/roadiz/core-bundle-dev-app/commit/128c5304c1164eab24792c46919269f20fdd2d8f))

### Refactor

- Removed base RozierApp class when possible, added LogTrail service for publishing message in session and logger - ([539806d](https://github.com/roadiz/core-bundle-dev-app/commit/539806d9bda2a3d6e1ee480c3fa3e357458f46d3))
- Removed base assignation data for Twig templating, moved all globals to TwigExtensions - ([acb892a](https://github.com/roadiz/core-bundle-dev-app/commit/acb892af4034ad14748a3b56e775147bd26feb55))
-  [**breaking**]Delete unused CompatBundle Controller methods - ([a79d46b](https://github.com/roadiz/core-bundle-dev-app/commit/a79d46b1f843820e9e7484e1981591b6d50a2310))
-  [**breaking**]Delete deprecated AppController::makeResponseCachable - ([e304ce2](https://github.com/roadiz/core-bundle-dev-app/commit/e304ce2669f0d2cd37f77480470e9a9f53d78b0e))
- Use friendsofphp/php-cs-fixer instead of squizlabs/php_codesniffer ([#22](https://github.com/roadiz/core-bundle-dev-app/issues/22)) - ([e53f8c9](https://github.com/roadiz/core-bundle-dev-app/commit/e53f8c9285003ec019cb9b75d0762a8006ab097a))

### Testing

- Allow testing on php 8.4 - ([a2399b2](https://github.com/roadiz/core-bundle-dev-app/commit/a2399b2b5f8173100cf15392d3472e571594796b))

## [2.3.31](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.30...v2.3.31) - 2024-10-26

### Bug Fixes

- **(DtsGenerator)** Fixed .d.ts file header generation with latest @roadiz/types package - ([49aca37](https://github.com/roadiz/core-bundle-dev-app/commit/49aca375f0e51ec81bfa4a044c8924740067218a))

## [2.3.30](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.29...v2.3.30) - 2024-10-25

### Bug Fixes

- Updated MySQL reserved words list - ([277fd69](https://github.com/roadiz/core-bundle-dev-app/commit/277fd6979e648f526c9c7391faba6bc8cd37e7ff))

## [2.3.29](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.28...v2.3.29) - 2024-10-10

### Bug Fixes

- Allow duplicated documents when embedding audio embed covers, fix #19 - ([e61e2ee](https://github.com/roadiz/core-bundle-dev-app/commit/e61e2ee7f6caf12275a86519085e50d41917003b))
- Do not throw exception on bad page and itemPerPage argument, just use defaults fix #20 - ([e051822](https://github.com/roadiz/core-bundle-dev-app/commit/e05182222564e2a4dd59048cbac5d7771fc99d82))

### Refactor

- **(EntityGenerator)** Simplify namespaces - ([53302bb](https://github.com/roadiz/core-bundle-dev-app/commit/53302bbb1cbb556d5c121cb3f8c15d8c40684f32))
- **(EntityGenerator)** Use `nette/php-generator` ([#18](https://github.com/roadiz/core-bundle-dev-app/issues/18)) - ([bf73af2](https://github.com/roadiz/core-bundle-dev-app/commit/bf73af20e99c5b254cfede7883895e570f9ed970))

## [2.3.28](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.27...v2.3.28) - 2024-09-24

### Bug Fixes

- **(Documents)** Do not throw `UnableToMoveFile` when document `filename` changes because we update the whole file - ([da5386e](https://github.com/roadiz/core-bundle-dev-app/commit/da5386e0cab580ec1a414f91779c1a1fbcc14160))
- Do not format `null` user.lastLogin date - ([37aafec](https://github.com/roadiz/core-bundle-dev-app/commit/37aafecda727de70bd8457b34e5913e9c941e698))
- remove restart worker - ([4cfe40f](https://github.com/roadiz/core-bundle-dev-app/commit/4cfe40f2b02ceb80ac75e568c2c1f7696a6ace97))
- Use `lexik_jwt_authentication.on_authentication_success` event to update user last login date - ([fbe532f](https://github.com/roadiz/core-bundle-dev-app/commit/fbe532f303bd732673b937c8c89e1f9d1a293505))

### CI/CD

- Simplify dev docker images with no init overhead - ([a9ba4a4](https://github.com/roadiz/core-bundle-dev-app/commit/a9ba4a4b3f89efa8531b0315042903a4c7912ebf))

### Features

- **(UserBundle)** Add FrontendLoginLinkHandler and updated README ([#15](https://github.com/roadiz/core-bundle-dev-app/issues/15)) - ([9045642](https://github.com/roadiz/core-bundle-dev-app/commit/9045642dd9865de9ea8cbbcf6901e303ef72c2c3))
- **(UserBundle)** Improved documentation - ([24193eb](https://github.com/roadiz/core-bundle-dev-app/commit/24193ebf43ff3ec64ba42b59ccac90eae0e55950))
- **(UserBundle)** Extract common logic between UserInput and PasswordlessUserInput - ([bd11480](https://github.com/roadiz/core-bundle-dev-app/commit/bd11480483fd40570fcdfd9a28b5b7037ccd2496))
- **(UserBundle)** Added password-less public user creation and login link - ([c86889d](https://github.com/roadiz/core-bundle-dev-app/commit/c86889d1e887e9fe68d62f147ba67cd31860a7cd))
- **(Users)** Added `users:inactive` console command to list and purge never logging-in users with Role filtering - ([6475423](https://github.com/roadiz/core-bundle-dev-app/commit/6475423bf30b277583740574d4ac94d0ba8c51a6))

## [2.3.27](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.26...v2.3.27) - 2024-09-13

### ⚠ Breaking changes

- Roadiz requires php 8.2 minimum

### Bug Fixes

- fixed usage view with fieldName - ([c0a3e07](https://github.com/roadiz/core-bundle-dev-app/commit/c0a3e0738c1aec1487bc5e171d446332c1a7be5f))

### Documentation

- Improved README and added Bruno collection - ([ae36c59](https://github.com/roadiz/core-bundle-dev-app/commit/ae36c599f0d1831263f1fec0f11785335fa4d3ca))

### Features

- Use Twig global for `main_color` variable - ([106b564](https://github.com/roadiz/core-bundle-dev-app/commit/106b5642450960332acacff50728ee0647101483))
-  [**breaking**]Upgraded jwt libraries and drop php8.1 support. - ([9c82755](https://github.com/roadiz/core-bundle-dev-app/commit/9c827553751bf262611a20870116dde4b03d125b))
- Always use JMS serializer for Ajax explorer responses - ([d3638ef](https://github.com/roadiz/core-bundle-dev-app/commit/d3638ef316bf8476a980dc41c4b926045c475a8f))
- Use ExplorerItemFactory to provide explorerItems and make them overrideable - ([3a12223](https://github.com/roadiz/core-bundle-dev-app/commit/3a12223feed14c6df925f5a2c1eca0c8a48189ce))

### Refactor

- All ajax explorer models use `AbstractExplorerItem` class to uniformize API properties - ([2728a14](https://github.com/roadiz/core-bundle-dev-app/commit/2728a141c342eb3bd9eae1f285a32ac3f96b6d74))
- Deprecated `Themes\Rozier\Models\ModelInterface`, changed `NodeModel` and `NodeSourceModel` to use AbstractExplorerItem - ([c50b430](https://github.com/roadiz/core-bundle-dev-app/commit/c50b4304a98d0c9d04620d9ea9ca32e39ec3cc69))

## [2.3.26](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.25...v2.3.26) - 2024-08-27

### Bug Fixes

- Missing `processable` property for backoffice Explorer thumbnails - ([72e2195](https://github.com/roadiz/core-bundle-dev-app/commit/72e21955c7024a085555edfadeffb5abe00f97ae))

### Refactor

- Use multi-process `documents:downscale` command. Reduce conditions deepness with early return pattern - ([e255e0f](https://github.com/roadiz/core-bundle-dev-app/commit/e255e0f9b675bb4195f17d6eb1e1cefe8c8d21ea))

## [2.3.25](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.24...v2.3.25) - 2024-08-26

### Bug Fixes

- Set translation and locale to be used in Request context from Roadiz ResourceInfo - ([a444bc9](https://github.com/roadiz/core-bundle-dev-app/commit/a444bc98026c55d628b4465238c832da0eb473fb))

## [2.3.24](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.23...v2.3.24) - 2024-08-26

### Bug Fixes

- Do not use array reference for ConfigurableExplorerItem.php anymore - ([6a23ba0](https://github.com/roadiz/core-bundle-dev-app/commit/6a23ba032d174e58545f85bf81f2cdaf1760b154))

## [2.3.23](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.22...v2.3.23) - 2024-08-02

### Bug Fixes

- Fixed StringHandler camelCase method with lc_first - ([47c7798](https://github.com/roadiz/core-bundle-dev-app/commit/47c7798dc33e6453dd8028eaebb41f62fe0e528b))
- StringHandler.php camelCase - ([facee39](https://github.com/roadiz/core-bundle-dev-app/commit/facee39d8ae8273ec423e18be913077493e31a90))

### Features

- Added backoffice login-link authentication - ([2a5efeb](https://github.com/roadiz/core-bundle-dev-app/commit/2a5efebe1487915f7c91090e8f5258e7cec6f88f))

### Styling

- Updated login styles - ([b661321](https://github.com/roadiz/core-bundle-dev-app/commit/b661321965184349e4e263515e6641f2592964c9))

## [2.3.22](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.21...v2.3.22) - 2024-08-01

### Bug Fixes

- Do not require a `themes` folder at project root - ([02b2e1c](https://github.com/roadiz/core-bundle-dev-app/commit/02b2e1cf242c8b8f63fb9caaa6d8eca0220ec53b))

## [2.3.21](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.20...v2.3.21) - 2024-07-29

### ⚠ Breaking changes

- Upgraded to ApiPlatform 3.3 - requires config changes
- Changed all node exports to CSV format.
- Pass NodesSources repository entityClass to parent constructor. Changed NodesSourcesRepository constructor signature.

### Bug Fixes

- **(Style)** Fixed explorer drawer item style to allow long titles and breadcrumbs - ([c621b6a](https://github.com/roadiz/core-bundle-dev-app/commit/c621b6ae459724f548867b5a9be8d85f4f472e91))
- Added autocomplete on login template - ([7369d9c](https://github.com/roadiz/core-bundle-dev-app/commit/7369d9cb4f56fd7779d19d8377e48323f74aeace))
- Sync indexes on NodesSources entity and NodesSourcesInheritanceSubscriber - ([a604e8b](https://github.com/roadiz/core-bundle-dev-app/commit/a604e8bfb02b2d41ce45ea58ee6b494321f9beb0))
- Fixed OpenIdJwtConfigurationFactory configuration - ([3db3793](https://github.com/roadiz/core-bundle-dev-app/commit/3db379358b1d4507b00f57024ec9f8532a7f2693))

### Features

-  [**breaking**]Upgraded to ApiPlatform 3.3 - requires config changes - ([0fce406](https://github.com/roadiz/core-bundle-dev-app/commit/0fce4065de7afa921e070c793c05b82cdef43782))
-  [**breaking**]Changed all node exports to CSV format. - ([dc6d099](https://github.com/roadiz/core-bundle-dev-app/commit/dc6d099a6fc382cd23ab5567350469bd83a10b1f))
-  [**breaking**]Pass NodesSources repository entityClass to parent constructor. Changed NodesSourcesRepository constructor signature. - ([aa917f3](https://github.com/roadiz/core-bundle-dev-app/commit/aa917f30a81552f7ccd2256b1d041ed1dc513471))

### Testing

- Skip database depend tests when no database is available - ([7d59ed6](https://github.com/roadiz/core-bundle-dev-app/commit/7d59ed6797a9988e66e38839b06a3d224dbdc304))
- Added application tests with database fixtures and API test cases - ([4b6e910](https://github.com/roadiz/core-bundle-dev-app/commit/4b6e910f75ec128244512e90a0999bd7820a0fc0))
- Fix test phpunit environment and initial data migration - ([018565d](https://github.com/roadiz/core-bundle-dev-app/commit/018565dc41784ac57b81b495bdec2cfc2cb450ef))
- Install Roadiz database and fixture on phpunit if mysql server is available - ([ae84508](https://github.com/roadiz/core-bundle-dev-app/commit/ae84508c2590ae87dabd01315739fe3c0897b735))

## [2.3.20](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.19...v2.3.20) - 2024-07-13

### Bug Fixes

- Do not crash Doctrine metadata if NodesSources class does not exist. - ([93d84df](https://github.com/roadiz/core-bundle-dev-app/commit/93d84df1019c5fbb04ee3622e4cfe5085ed4ef41))
- Missing doctrine/doctrine-bundle dependency in sub-packages - ([c019a62](https://github.com/roadiz/core-bundle-dev-app/commit/c019a628d70327844568022cee35ad009104d0d6))
- Missing dependency in Roadiz Model package - ([303a2f5](https://github.com/roadiz/core-bundle-dev-app/commit/303a2f57af38e0b9b0fd925593c8fe62d672b34f))

### Features

- Made OpenId and Jwt bundle use symfony/http-client instead of guzzle - ([c4c368e](https://github.com/roadiz/core-bundle-dev-app/commit/c4c368ed83b210531f92da221f0907324528054b))

## [2.3.19](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.18...v2.3.19) - 2024-07-12

### Bug Fixes

- Fixed RequestDataCollector - ([4aa997a](https://github.com/roadiz/core-bundle-dev-app/commit/4aa997ac2605e0c1283100473d050923cdeba3c0))
- Fixed CacheController twig template - ([1d9d203](https://github.com/roadiz/core-bundle-dev-app/commit/1d9d20356329442b244eaa12020bbd629ed6aba9))
- Use constructor promotion for all final classes when possible - ([0513183](https://github.com/roadiz/core-bundle-dev-app/commit/0513183efb1146fc5a248257632240a745721de4))
- Fixed simple.html.twig Twig template with rz-accent-color for login and custom-form - ([2fa84b6](https://github.com/roadiz/core-bundle-dev-app/commit/2fa84b662046cefdc1c000c5ec002824221651ca))
- Get rid of `cssAction` route and use CSS vars for node, tag, attribute, custom-form, folder accent colors - ([06548e2](https://github.com/roadiz/core-bundle-dev-app/commit/06548e2f129a22c96a81b248f725a98e62fe54af))
- Use NodeSourceXlsxSerializer in Export and Search node controllers - ([00b96e4](https://github.com/roadiz/core-bundle-dev-app/commit/00b96e437fb03842a5f9caee2d542e6b6a7d8b13))
- Fixed unit tests namespaces, moved to tests folder and use `autoload-dev` composer directive - ([f8092dc](https://github.com/roadiz/core-bundle-dev-app/commit/f8092dce03b81a3d523d4a44b56a6e5796b08d0e))

### Features

- Export custom-form answers into CSV file instead of Xlsx - ([5da1a44](https://github.com/roadiz/core-bundle-dev-app/commit/5da1a448bc62ebe5373d0a2b8b2341fd801dca34))
- Added deprecation notices about `RZ\Roadiz\CoreBundle\Xlsx` services - ([a9af918](https://github.com/roadiz/core-bundle-dev-app/commit/a9af9187b7196c528250f19febf73877d22db4da))

## [2.3.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.17...v2.3.18) - 2024-07-05

### Bug Fixes

- **(Document)** Remove Documents used by CustomFormAnswer from unused repository method - ([f5289b8](https://github.com/roadiz/core-bundle-dev-app/commit/f5289b884266c1366d936f3c5f9690ed16dcf5b1))
- **(EmailManager)** Removed EmailManager and ContactFormManager direct usage. Use their *Factory service to avoid sharing service data between async requests. - ([80e25e5](https://github.com/roadiz/core-bundle-dev-app/commit/80e25e52319213bde65d2ca5021bbcf083870e6a))

## [2.3.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.16...v2.3.17) - 2024-07-05

### Bug Fixes

- **(Serialization)** Always falls back on default translation if no translation for Tag, Folder and Document entities - ([0f0ceed](https://github.com/roadiz/core-bundle-dev-app/commit/0f0ceeda64b6deb57d4dfebfcf45826736507211))

## [2.3.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.15...v2.3.16) - 2024-07-02

### Bug Fixes

- Missing `RealmRepository::findByNodeWithSerializationGroup` method - ([aac6e4e](https://github.com/roadiz/core-bundle-dev-app/commit/aac6e4e3eda25967908a0a9d2789c799acf82b0a))
- Missing `NodesTagsRepository` - ([b80548d](https://github.com/roadiz/core-bundle-dev-app/commit/b80548de67835ea4fb05374f3670972940cad754))
- `StringHandler::variablize` method with non-alphanum characters - ([6db4486](https://github.com/roadiz/core-bundle-dev-app/commit/6db4486e7414f3cb2335b56455debbaa86175930))

### Features

- Added required column in custom-form field listing view - ([f184d4e](https://github.com/roadiz/core-bundle-dev-app/commit/f184d4e1ca294e3c5cbd12a0998474979430c736))
- Transform CustomFormField `groupName` to DataList to improve user experience - ([676a016](https://github.com/roadiz/core-bundle-dev-app/commit/676a0161ad593e2efbfdcd4f0a15db8086b28425))
- Added CustomFormField `autocomplete` field to provide HTML autocomplete hint - ([6b8c3e7](https://github.com/roadiz/core-bundle-dev-app/commit/6b8c3e722e0c4385587f3fcd2566d6e04f9e68c1))
- Upgrade rezozero/tree-walker package - ([d90c04a](https://github.com/roadiz/core-bundle-dev-app/commit/d90c04ae736629a0d6618022b866fa625da7c958))

## [2.3.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.14...v2.3.15) - 2024-06-26

### Bug Fixes

- Still execute migration Version20240318204224 when there are no node_type_fields: i.e at Roadiz first install - ([6fda4a9](https://github.com/roadiz/core-bundle-dev-app/commit/6fda4a9b55361d9d49e847c79cc1876f5f3cce0a))

## [2.3.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.13...v2.3.14) - 2024-06-21

### Bug Fixes

- Fixed `null` newParent parameter for Ajax Node/Tag/Folder controllers - ([81d3570](https://github.com/roadiz/core-bundle-dev-app/commit/81d3570abc5c5b4dae139b71da03b6b6094c66da))
- Improved Ajax controllers and fixed setting `null` newParent as `string` - ([07a6df3](https://github.com/roadiz/core-bundle-dev-app/commit/07a6df382021a68a631dd45a373311d5707f63b7))

## [2.3.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.12...v2.3.13) - 2024-06-19

### Bug Fixes

- Removed duplicated Twig templates - ([a6461a1](https://github.com/roadiz/core-bundle-dev-app/commit/a6461a1952b238e9c3554a045a7226ac51f81c07))

## [2.3.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.11...v2.3.12) - 2024-06-17

### Bug Fixes

- **(Nodes)** Fixed node offspring resolution cache with new `NodeOffspringResolverInterface` service - ([cf62690](https://github.com/roadiz/core-bundle-dev-app/commit/cf62690c623bdba20812afb557538720b53b2abb))

## [2.3.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.10...v2.3.11) - 2024-06-17

### Bug Fixes

- **(Attributes)** Fixed AttributeValueRepository findByAttributable method preventing fetch attribute values without translations. Fixed AttributeChoiceType still requesting entityManager. - ([1ce795e](https://github.com/roadiz/core-bundle-dev-app/commit/1ce795ec77ac85af9aeee2d8d43520b21d214791))

## [2.3.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.9...v2.3.10) - 2024-06-14

### Bug Fixes

- Pass FormInterface to `bulkAction` to update bulk item with a form field data. - ([8d46507](https://github.com/roadiz/core-bundle-dev-app/commit/8d4650767dcaa183c135c4043ffd1cfea4dc64d6))

## [2.3.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.8...v2.3.9) - 2024-06-13

### ⚠ Breaking changes

- AbstractPathNormalizer `__construct` signature changed (added Stopwatch).

### Bug Fixes

- **(UI)** Fixed collapsable nestable node-tree state, in ajax navigation - ([2546848](https://github.com/roadiz/core-bundle-dev-app/commit/2546848fc3b53b2289fd65e7d365f240970573b8))
- Do not use Symfony Inflector yet: wrongly pluralizes "nodes_sources" to "nodes_sourcess" - ([e1eb282](https://github.com/roadiz/core-bundle-dev-app/commit/e1eb28261eabb672b70d7e42038e1ec50d5fd187))

### Features

- **(Doctrine)** Roadiz repository extends `ServiceEntityRepository`. Removed `Paginator` return type from all `findBy` and `searchBy` methods. - ([b7a91a9](https://github.com/roadiz/core-bundle-dev-app/commit/b7a91a9695e87b220ab26f049e9290b803e801b6))
- **(Node)** New `NodeInterface` to gather `Node` doctrine entity and its DTOs into Workflow and Widgets - ([90e7d4e](https://github.com/roadiz/core-bundle-dev-app/commit/90e7d4e9aca747952a072cc3f66fe60d69d58672))
- **(NodeTree)** Use Doctrine DTO to optimize node-tree walking in backoffice - ([15aad4a](https://github.com/roadiz/core-bundle-dev-app/commit/15aad4a3af930bd3bb75cecf29cce8b193b68d7d))
- Added security layer on NodesSources form type for each node-type-field (NodeTypeFieldVoter) - ([29b0332](https://github.com/roadiz/core-bundle-dev-app/commit/29b03327001d3b27db38928b5c7eee758bf1a9a6))
- Added customizable `getDefaultRouteParameters` in AbstractAdminController - ([899b397](https://github.com/roadiz/core-bundle-dev-app/commit/899b39788c25d9b735dc1d049684b4303d8b42a1))

### Performance

-  [**breaking**]Added `Stopwatch` to `AbstractPathNormalizer` to profile all serialization normalizers. - ([0f211b5](https://github.com/roadiz/core-bundle-dev-app/commit/0f211b5bcbc7bb0bec5d4ad59edb8324a330a881))

## [2.3.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.7...v2.3.8) - 2024-06-07

### Performance

- Do not execute `RealmSerializationGroupNormalizer` if there are no realms setup with a serialization_group. - ([32da06d](https://github.com/roadiz/core-bundle-dev-app/commit/32da06dc98312371d230fd70f7c464b5b931d4f6))

## [2.3.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.6...v2.3.7) - 2024-06-06

### Features

- **(CoreBundle)** Made preview required RoleName configurable - ([1f94711](https://github.com/roadiz/core-bundle-dev-app/commit/1f947114846778923527effa243538e7b49316d1))

## [2.3.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.5...v2.3.6) - 2024-06-04

### Features

- **(NodeType)** Added `sortingAttributesByWeight` boolean option for NodeType - ([becf83e](https://github.com/roadiz/core-bundle-dev-app/commit/becf83e34f2242545f78b8496465f8a2a30777f3))

## [2.3.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.4...v2.3.5) - 2024-06-03

### Bug Fixes

- Undefined JS var - ([cb67bec](https://github.com/roadiz/core-bundle-dev-app/commit/cb67bec1803b28a2ab356d4a4ad9697f32f672fd))

## [2.3.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.3...v2.3.4) - 2024-06-03

### Bug Fixes

- **(UI)** Fixed drag and drop custom-form fields, node-type fields and attribute-values by setting new position against previous or next element id - ([1c929fc](https://github.com/roadiz/core-bundle-dev-app/commit/1c929fcdf5c636a77a7ec3730895c0790e1a9c09))
- Fixed Roadiz data collector - ([1c65a0c](https://github.com/roadiz/core-bundle-dev-app/commit/1c65a0c81f7967a72394e0d56114784db3d67a64))

### Features

- **(Attributes)** Added Attribute `weight` field to sort filtered lists. - ([cbcc6e6](https://github.com/roadiz/core-bundle-dev-app/commit/cbcc6e682f0783b9da02454f411fe06f0417f0cb))
- Run doctrine:migration:migrate from main Roadiz install command - ([5ccb7ca](https://github.com/roadiz/core-bundle-dev-app/commit/5ccb7caab351aa1bfba289b90894cee6e9b4bbcf))
- Migrate MessageHandlers to AsMessageHandler attribute - ([51bc2d3](https://github.com/roadiz/core-bundle-dev-app/commit/51bc2d31f923b9287b91279c2cd129dc8b46e7ed))
- Switched to php8.3 - ([7970e3c](https://github.com/roadiz/core-bundle-dev-app/commit/7970e3cfe05f4086d188edefbdab1599d0ce1bf1))
- Migrated to `AsDoctrineListener` and removed useless TablePrefixSubscriber.php - ([ab57bbe](https://github.com/roadiz/core-bundle-dev-app/commit/ab57bbef555abbf109e1076b816bda8248f36524))

## [2.3.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.2...v2.3.3) - 2024-05-31

### Bug Fixes

- Display attribute code in list with usage count - ([4f88a0a](https://github.com/roadiz/core-bundle-dev-app/commit/4f88a0a1a854be03db31d254849ddb9596acd631))

## [2.3.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.1...v2.3.2) - 2024-05-27

### Bug Fixes

- **(OpenId)** Drop Guzzle client for Symfony Http client and silent open-id misconfiguration errors on Discovery - ([4fe292f](https://github.com/roadiz/core-bundle-dev-app/commit/4fe292f66932d98b22057df6b341afa4e2735fab))
- **(User)** Fixed user-list image when no picture - ([399bd91](https://github.com/roadiz/core-bundle-dev-app/commit/399bd9140341d67b8779317082af9cd268728466))
- Throw 400 when requesting explorer entities with bad node-type-field id - ([883bc71](https://github.com/roadiz/core-bundle-dev-app/commit/883bc715ec0013c8652d53effd1105c5d9b4e517))

## [2.3.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.3.0...v2.3.1) - 2024-05-22

### Bug Fixes

- **(Node)** Always set node TTL against its node-type - ([a772d06](https://github.com/roadiz/core-bundle-dev-app/commit/a772d065602cf7411ae7a090707e3809f7c6e9f4))

## [2.3.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.15...v2.3.0) - 2024-05-15

### Bug Fixes

- **(Security)** Fixed `NodeVoter` accepting `UserInterface` for OpenId accounts - ([e9dc229](https://github.com/roadiz/core-bundle-dev-app/commit/e9dc229853a56ccae34730de10ed4935e72e0364))
- Fixed Attributes import - ([9023668](https://github.com/roadiz/core-bundle-dev-app/commit/90236689350a01e850332282791dec2382aef6b2))
- Fixed permission for nodesTranstypePage action menu button - ([151878e](https://github.com/roadiz/core-bundle-dev-app/commit/151878e7cce5b58da2c9c9b6ce48b9d26e707f9d))

### Features

- **(Documents)** Set SvgRenderers higher priority than ImageRenderer - ([920f273](https://github.com/roadiz/core-bundle-dev-app/commit/920f273c1671f9887abbe19c084bfd8361f0987c))
- **(Documents)** Improved $mimeToIcon with additional mime-types and new `3d` category. - ([898264f](https://github.com/roadiz/core-bundle-dev-app/commit/898264fa246334137b0d804ffef66e1cc3e230e4))
- **(OpenId)** Added `force_ssl_on_redirect_uri` open_id configuration to allow `http` redirectUri - ([352bf79](https://github.com/roadiz/core-bundle-dev-app/commit/352bf796344e44b0ebfcd2f569697bf638396319))
- Made Gravatar optional with roadiz_core.useGravatar config option - ([6e8c396](https://github.com/roadiz/core-bundle-dev-app/commit/6e8c3965ee83c118bc826271fec8e9a6975b8a70))
- Fixed api-platform version to 3.2 - ([6501910](https://github.com/roadiz/core-bundle-dev-app/commit/6501910e6613a80c59d37754f5734e8bb60f7243))

### Styling

- Fixed User panel avatar icon when OpenId account - ([5829df7](https://github.com/roadiz/core-bundle-dev-app/commit/5829df7ecc90e9868fce148205dcb22d285aa44a))

## [2.2.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.14...v2.2.15) - 2024-04-19

### ⚠ Breaking changes

- Removed `$proximity` argument from `search` and `searchWithHighlight` SearchHandlerInterface methods

### Bug Fixes

- **(Documents)** Updated Dailymotion oembed discovery and iframe source generation. - ([2628f40](https://github.com/roadiz/core-bundle-dev-app/commit/2628f40dfe9e50139a16e759018d8ff356f11496))
- Allow OpenApi decoration with no `web_response_by_path` path - ([c74dc6f](https://github.com/roadiz/core-bundle-dev-app/commit/c74dc6f2f65cbfe0ed9082b99af40e72a9c1684d))
- Need to comment all bundle config api_resource definitions - ([cfd0c53](https://github.com/roadiz/core-bundle-dev-app/commit/cfd0c530297ae002410698b628b1e16dc806075a))
- Rewrote all api_resources config files with `resources:` prefix - ([40e5e9a](https://github.com/roadiz/core-bundle-dev-app/commit/40e5e9a4fe3b030858301e33c3a62924fcd2f4ea))

### Features

- **(Solr)** [**breaking**] Removed `$proximity` argument from `search` and `searchWithHighlight` SearchHandlerInterface methods - ([e0e36b5](https://github.com/roadiz/core-bundle-dev-app/commit/e0e36b51bd1eadc239dc5f5adea0ee0d7858375f))
- **(WebResponse)** Expose request attribute `_web_response_item_class` to store WebResponse item class name - ([e483039](https://github.com/roadiz/core-bundle-dev-app/commit/e483039982cf655012c25b5d72c6fc94c21be0fb))
- Set Request attribute `data` as WebResponse instead of WebResponse item. Changed LinkHeader and AddHeaders event subscribers to check if `data` is WebResponseInterface - ([a7da352](https://github.com/roadiz/core-bundle-dev-app/commit/a7da352e369d185c9531b0528c9835bf4010a82e))

## [2.2.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.13...v2.2.14) - 2024-03-20

### Bug Fixes

- Use `\DateTimeInterface` to check object types instead of `\DateTime` - ([9389865](https://github.com/roadiz/core-bundle-dev-app/commit/9389865ed9d2ef47e5c680b5bf519bd45111dea5))

## [2.2.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.12...v2.2.13) - 2024-03-08

### ⚠ Breaking changes

- Make sure you don't have fields with name longer than 50 characters before migrating. Migration can be skipped if so.
- Removed NodeTypeField `id` join column from NodesCustomForms, NodesSourcesDocuments and NodesToNodes relation tables to use `field_name` string column for loose relation. **Make sure to backup your database before performing this migration**.
- `node_type_name` JSON property is no-longer required in node-type JSON export files.
- Node constructor does not accept any argument anymore.

### Bug Fixes

- **(Documents)** Requires api-platform/metadata for unit tests - ([ae67dba](https://github.com/roadiz/core-bundle-dev-app/commit/ae67dba4325f43bae173dd250ad237b46767b60e))
- **(Setting)** Always format DateTimeInterface to string in settings even if type is wrongly set - ([3c9eda6](https://github.com/roadiz/core-bundle-dev-app/commit/3c9eda63c3bbf30e9feed9130d8701fb27397100))
- Error during back-porting from 2.3.x-dev - ([409eed2](https://github.com/roadiz/core-bundle-dev-app/commit/409eed2df003f3107ab5b73e2b9cbac56239c93a))
- Fixed AjaxNodesExplorerController with SearchResultsInterface - ([9231f42](https://github.com/roadiz/core-bundle-dev-app/commit/9231f42e35decc50aebdc7c4c1b3c9634b4edf64))
- Missing `orphanRemoval: true` on non-nullable OneToMany relationships - ([019b353](https://github.com/roadiz/core-bundle-dev-app/commit/019b3534ba89effa1479673382e2150164f63973))
-  [**breaking**]Removed NodeTypeInterface from Node constructor, Removed ThemeRoutesLoader.php - ([0816525](https://github.com/roadiz/core-bundle-dev-app/commit/08165257777756f954be303719659ec7070a586e))
- LoginController.php with random images - ([032e68e](https://github.com/roadiz/core-bundle-dev-app/commit/032e68e7cd184b7a4be7c88397dad8ac41a15c70))
- Moved AbstractDateTimedPositioned.php to CoreBundle to avoid requiring ApiPlatform on Models - ([359c026](https://github.com/roadiz/core-bundle-dev-app/commit/359c026527e1d8a61eaa2c27e3471e05270a6559))

### Documentation

- Temporary CHANGELOG.md - ([1df3c21](https://github.com/roadiz/core-bundle-dev-app/commit/1df3c21ec6b1ac8a414bf5c01aa28773059929eb))

### Features

- Expose WebResponse optional `maxAge` and populate with Node's TTL when available - ([1a020de](https://github.com/roadiz/core-bundle-dev-app/commit/1a020de46bde509543e806903c4cedc9c5ae7963))
-  [**breaking**]Reduce NodeTypeField name to maximum 50 characters long. - ([8d7529a](https://github.com/roadiz/core-bundle-dev-app/commit/8d7529aad953f5b4f5689672df9fd6ae725bc89f))
-  [**breaking**]Removed NodeTypeField `id` join column from NodesCustomForms, NodesSourcesDocuments and NodesToNodes relation tables to use string column for loose relation. - ([fb5a2d8](https://github.com/roadiz/core-bundle-dev-app/commit/fb5a2d812cd5544d9c34d00dc6e787f2dc5a0749))
-  [**breaking**]Removed NodeTypeFieldObjectConstructor.php for app:install to avoid conflicts between object construction and dropping all fields. `node_type_name` JSON property is no-longer required - ([6a30b32](https://github.com/roadiz/core-bundle-dev-app/commit/6a30b32b7720cc761b57c34b5555bb50bdcf5f5d))
- Upgrade to doctrine/orm ~2.19.0 - ([b14f5be](https://github.com/roadiz/core-bundle-dev-app/commit/b14f5bef13870c6c4c929b1fe914295e89e00751))

### Refactor

- Removed deprecated AppController.php and Handler methods. Removed FrontendController.php. - ([4c72de2](https://github.com/roadiz/core-bundle-dev-app/commit/4c72de294546bcf4666924697be406ec84d6f84a))
- Some constructor args refactoring, remove direct dependency on KernelInterface - ([de5356f](https://github.com/roadiz/core-bundle-dev-app/commit/de5356f702520492ef2fb455eda93826f307d7f3))

### Testing

- Fixed tests directory - ([ad895dc](https://github.com/roadiz/core-bundle-dev-app/commit/ad895dccf9c701b0ae689c28eb4c58ef2c3ab997))
- Align all phpstan.neon levels - ([261c583](https://github.com/roadiz/core-bundle-dev-app/commit/261c5839ff4150bee3307e470cc9d3ea16fcaf78))
- Remove atoum from github actions - ([dff59c9](https://github.com/roadiz/core-bundle-dev-app/commit/dff59c9df3da2eae6a5ca2cdb18d24a3e230ad41))
- Replace atoum with PHPUnit for unit tests - ([49f315f](https://github.com/roadiz/core-bundle-dev-app/commit/49f315f99b1a4c5110105f11eae1327af264b9f1))

## [2.2.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.11...v2.2.12) - 2024-03-08

### Bug Fixes

- **(Documents)** Do not try to render private Document URLs even for thumbnails - ([57ee606](https://github.com/roadiz/core-bundle-dev-app/commit/57ee606e35b8e2cd2b5327cd47593a4925ff0b90))

### Refactor

- Removed deprecated Packages.php - ([d8f7511](https://github.com/roadiz/core-bundle-dev-app/commit/d8f75116ee6740e21b4bffc531585a3457632f7d))

## [2.2.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.10...v2.2.11) - 2024-03-07

### Bug Fixes

- **(Trees)** Fixed tag and folder trees when they display first created translation instead of user chosen translation - ([87878c2](https://github.com/roadiz/core-bundle-dev-app/commit/87878c28e56e8812041e6c506d2db96e2c5c05c7))

### Refactor

- Use constructor readonly initializers on Ajax controllers - ([ce01609](https://github.com/roadiz/core-bundle-dev-app/commit/ce016097734698486d84fefa209c075db0c02c3b))

## [2.2.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.9...v2.2.10) - 2024-03-07

### Bug Fixes

- **(NodeTypes)** Do not update DB schema when importing a NodeType JSON file. Fixes `app:install` command which updated JSON files and schema instead of just importing Types. - ([80f7a86](https://github.com/roadiz/core-bundle-dev-app/commit/80f7a86d20994e2fce09cf6e2f9cf57a6a6dad3f))

## [2.2.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.8...v2.2.9) - 2024-03-07

### Bug Fixes

- **(AttributeValue)** Always join Node to filter out attribute values linked to not-published nodes. - ([cdd4158](https://github.com/roadiz/core-bundle-dev-app/commit/cdd41580b85f7781a4a9c4d0a7060b9e26bb0d6d))

## [2.2.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.7...v2.2.8) - 2024-03-07

### ⚠ Breaking changes

- Switched to ApiPlatform 3.2, make sure to upgrade `bundles.php` file and `api_platform.yaml` configuration

### Bug Fixes

- **(Realms)** Fixed realm cache-key user awareness - ([ce71706](https://github.com/roadiz/core-bundle-dev-app/commit/ce7170684520e05fbd6f1b47c3b847ba138f12f5))

### Features

- **(Admin)** Create an update event for each bulk entity - ([7ca5792](https://github.com/roadiz/core-bundle-dev-app/commit/7ca57920922893e58bd37031a81494faaa33488e))
- **(CustomForms)** Made NodesCustomForms.php relation columns not nullable for index performance - ([dba0237](https://github.com/roadiz/core-bundle-dev-app/commit/dba02370ac5bd4fd8cf93d8d610ea7a51c4e1d7e))
- **(Documents)** Made NodesSourcesDocuments.php relation columns not nullable for index performance - ([167b2dd](https://github.com/roadiz/core-bundle-dev-app/commit/167b2dd3934b90ba40b6940605f12b700cb341bc))
- **(Nodes)** Made NodesToNodes.php relation columns not nullable for index performance - ([bd9f5d6](https://github.com/roadiz/core-bundle-dev-app/commit/bd9f5d63e5ccb2cdfb600d77564fd19c2f24d113))
- **(Realms)** Made RealmNode.php realm_id column not nullable for index performance - ([153d53c](https://github.com/roadiz/core-bundle-dev-app/commit/153d53cc2f8a1aefe3d0639d9b1b87f191fd976b))
-  [**breaking**]Upgrade to ApiPlatform 3.2 - ([4962d87](https://github.com/roadiz/core-bundle-dev-app/commit/4962d87b316a9fac6a0163eaabf23987a94c4bf0))

### Performance

- Missing `node_parent_position` composite index - ([9147b6b](https://github.com/roadiz/core-bundle-dev-app/commit/9147b6bb03a7176ee05257eed5fc6ca66c8c7e78))
- Made all foreign key columns not nullable for index performance - ([fd90805](https://github.com/roadiz/core-bundle-dev-app/commit/fd908058e2856c58cca0d1eba582bee020145a3c))

## [2.2.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.6...v2.2.7) - 2024-02-27

### Bug Fixes

- Lighten Tag and NodesSources serialization with `tag_documents` and `tag_color` serialization groups - ([6890501](https://github.com/roadiz/core-bundle-dev-app/commit/68905012e4200983a2a054d5ac71f4e0f05949cf))

## [2.2.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.5...v2.2.6) - 2024-02-25

### Bug Fixes

- **(Search)** Missing `hl.q` Solr param when requesting highlight with complex queries - ([ae7fb60](https://github.com/roadiz/core-bundle-dev-app/commit/ae7fb60a11445a1ba0a2e39b51b8b713f2a9d919))

### Styling

- Fixed roadiz icon position when no custom image set - ([cfaf751](https://github.com/roadiz/core-bundle-dev-app/commit/cfaf751a390d9bf0dd49fac3646738274766d661))
- Upgraded Backoffice user-panel and admin-menu sub-nav items - ([744aec2](https://github.com/roadiz/core-bundle-dev-app/commit/744aec23b2990b89bfee60f0751a39c844a5bcbc))

## [2.2.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.4...v2.2.5) - 2024-02-23

### Bug Fixes

- Prevent some api endpoint routes to trigger session from LocaleSubscriber - ([fa63c8c](https://github.com/roadiz/core-bundle-dev-app/commit/fa63c8cc0cde00bb328e42724a92223d79e6ec58))

### Features

- Prevent creating same NodeTypeField name but with different doctrine type. - ([d4a5c58](https://github.com/roadiz/core-bundle-dev-app/commit/d4a5c583d8208fd289126f5338b0dda7f861a90f))

## [2.2.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.3...v2.2.4) - 2024-02-21

### ⚠ Breaking changes

- NodesSources `metaKeyword` and Node `priority` fields will be dropped.
- Setting encryption and crypto keys have been dropped, migrate all your secrets to symfony:secrets to get only one secure vault.

Remove any crypto configuration from `config/packages/roadiz_core.yml`:

```yaml
    security:
        private_key_name: default
```
- `getResultItems` method will always return `array<SolrSearchResultItem>` no matter item type or highlighting.
- Regenerate your api platform resource YAML files, or rename `getByPath` operation to `%entity%_get_by_path`
- Command constructor signatures changed

### Bug Fixes

- Fixed fetching non-ISO locale from database and querying result cache - ([6a1ec32](https://github.com/roadiz/core-bundle-dev-app/commit/6a1ec3292c20fa11e9f026535630711fc6e6ac8e))
- Fixed maintenance mode exception when using API endpoints - ([02f0457](https://github.com/roadiz/core-bundle-dev-app/commit/02f045761a57f047f34c0d6e8a3e5209487be69c))

### Documentation

- Changed CHANGELOG generator to git-cliff - ([1de377b](https://github.com/roadiz/core-bundle-dev-app/commit/1de377bb3822a023ecd02db87dbd214a229cc297))

### Features

- **(Nodes)** [**breaking**] Removed useless NodesSources metaKeyword and Node priority fields. - ([e3bed58](https://github.com/roadiz/core-bundle-dev-app/commit/e3bed5894589327507add5dcd24868ad3fad10b2))
- **(NodesSources)** Respect user set TTL on nodes-sources during API requests - ([f1c66c2](https://github.com/roadiz/core-bundle-dev-app/commit/f1c66c2628fa7cb4c7860a4b69d91a40348c1487))
- **(Settings)** [**breaking**] Removed encrypted Settings. Use symfony:secret to store secrets. - ([ccec892](https://github.com/roadiz/core-bundle-dev-app/commit/ccec89210ba7e0a677f523b983ed168441d65d1d))
- Improved *locale* management by storing `_translation` into Request attributes during LocaleSubscriber - ([9e70e04](https://github.com/roadiz/core-bundle-dev-app/commit/9e70e04f068c677c20aa0becb98ca144517be279))
- Override `_api_operation` attribute as well when using `GetWebResponseByPathController` - ([89dd9a3](https://github.com/roadiz/core-bundle-dev-app/commit/89dd9a3cf8378749055ba7ddbeeae27cf838899f))
-  [**breaking**]Always use SolrSearchResultItem to wrap a single object from search engine results. - ([00ebe1d](https://github.com/roadiz/core-bundle-dev-app/commit/00ebe1df1d6db05d8a5fb54fa47d2b58f9db8230))
-  [**breaking**]Create different operation names for each Entity with WebResponse. - ([21fdc5c](https://github.com/roadiz/core-bundle-dev-app/commit/21fdc5cad7de5b6bce3d0ededd7fdab253485e37))
-  [**breaking**]Refactored command signatures - ([173a4fb](https://github.com/roadiz/core-bundle-dev-app/commit/173a4fbcec66c92125330ac3bb609f82c60d34f8))

### Performance

- Improved event subscriber registration and initialization - ([febf372](https://github.com/roadiz/core-bundle-dev-app/commit/febf372018ec54726914ba07ebba480acf1dc661))

## [2.2.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.2...v2.2.3) - 2024-02-09

### Bug Fixes

- Fixed Setting value with \DateTimeInterface - ([fa9acb5](https://github.com/roadiz/core-bundle-dev-app/commit/fa9acb574d68b88350247d77a2fdb0fbd9a30c9b))
- Fixed stateless with some listeners - ([b04faa2](https://github.com/roadiz/core-bundle-dev-app/commit/b04faa2a99167233328a5fdf6393cb2ae0041e2c))

### Features

- WebResponseDataTransformer must always transform PersistableInterface - ([de1226a](https://github.com/roadiz/core-bundle-dev-app/commit/de1226a45ac7d7e9bac7d4643810bae5f5f46deb))
- Allow WebResponse object instantiation overriding - ([8690594](https://github.com/roadiz/core-bundle-dev-app/commit/8690594d2cd4119ee575126f710f0c9ae12a26a5))
- Better overridability for WebResponses - ([1dff926](https://github.com/roadiz/core-bundle-dev-app/commit/1dff926798e5df990725aeb78e4243d528f6b658))
- Added more social network urls to head - ([b4f6863](https://github.com/roadiz/core-bundle-dev-app/commit/b4f68631c46442655208c922bf6d63e7c135e52c))

## [2.2.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.1...v2.2.2) - 2024-02-07

### Bug Fixes

- Prevent redirections to resolve a not-published resource. - ([665c031](https://github.com/roadiz/core-bundle-dev-app/commit/665c0316a40f487428c8277e5fd6cdd6b6dbba08))
- Removed explicit symfony-cmf/routing dependency - ([6daf32f](https://github.com/roadiz/core-bundle-dev-app/commit/6daf32f8ae25ab371ca7eba94945e41894959103))

### Features

- **(CoreBundle)** Refactored node routing - ([eea6399](https://github.com/roadiz/core-bundle-dev-app/commit/eea6399eef1dfef2ef242d1237fd4a539e97172f))
- **(EntityGenerator)** Added ApiProperty documentation for generated entities non-virtual fields - ([d6e4462](https://github.com/roadiz/core-bundle-dev-app/commit/d6e44626bd92ebaeeb275130138151efead59105))
- Added new `cron` testing commands to test if your cron jobs are executing - ([efdbaa5](https://github.com/roadiz/core-bundle-dev-app/commit/efdbaa59ba4930dc239e1aeaacf189828ef0cfd5))
- Added new `DataListTextType` to render HTML input with their datalist. - ([5316137](https://github.com/roadiz/core-bundle-dev-app/commit/5316137b85a1fd493fa657dfcbadd5be76690005))
- Added ApiProperty documentation for base entities fields - ([fa4a0be](https://github.com/roadiz/core-bundle-dev-app/commit/fa4a0be43309ebedcd5816d1f2650d9d07f2452f))
- Do not serialize tag slug manually - ([42747f1](https://github.com/roadiz/core-bundle-dev-app/commit/42747f1a957a13e1e555bc9e8ba53f03cdc752c5))

## [2.2.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.2.0...v2.2.1) - 2023-12-13

### Bug Fixes

- **(Api)** Added `AttributeValueQueryExtension` and `NodesTagsQueryExtension` to restrict tags and attributes linked to any published node. - ([cd2a017](https://github.com/roadiz/core-bundle-dev-app/commit/cd2a017e840ec5fed0efd5c0825bfcb3d09f6275))

## [2.2.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.51...v2.2.0) - 2023-12-12

### ⚠ Breaking changes

- Controller::get and Controller::has methods have been removed
- Requires PHP 8.1 minimum

### Features

- **(DtsGenerator)** Added `AllRoadizNodesSources` Typescript type - ([c249f37](https://github.com/roadiz/core-bundle-dev-app/commit/c249f375a9bf5a0e9d67bede61451dec40978cef))
- Improved `classicLikeComparison` for Node and NodesSources to search in attribute-values translations - ([d10dbbc](https://github.com/roadiz/core-bundle-dev-app/commit/d10dbbcc9cc0ac399a0e45b7a9200b7256feedf0))
-  [**breaking**]Upgraded to Symfony 6.4 LTS - ([0e37266](https://github.com/roadiz/core-bundle-dev-app/commit/0e37266d7ebb9f6b6a72d9e81714496a99fba8db))
-  [**breaking**]Require PHP 8.1 minimum - ([2fc0299](https://github.com/roadiz/core-bundle-dev-app/commit/2fc02997ac386c7de98b31bc38767271a9f77668))

## [2.1.51](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.50...v2.1.51) - 2023-11-20

### Bug Fixes

- Fixed missing entityManager flush to remove custom-form answer. - ([e9aa0ba](https://github.com/roadiz/core-bundle-dev-app/commit/e9aa0ba826244024426a0484a4e19a51008cbda2))

### Features

- Upgrade to ORM 2.17 and removed WITH joins on EAGER fetched relations - ([7aadd02](https://github.com/roadiz/core-bundle-dev-app/commit/7aadd028af6b37a8119f32b87283d10d1db1986d))

## [2.1.50](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.49...v2.1.50) - 2023-11-16

### Bug Fixes

- Prevent doctrine/orm to upgrade to 2.17.0: Associations with fetch-mode=EAGER may not be using WITH conditions - ([9ef566c](https://github.com/roadiz/core-bundle-dev-app/commit/9ef566cad69d256af5fbd37f20fbde9463e18a6f))
- Deprecated: Using ${var} in strings is deprecated, use {$var} instead - ([fae9914](https://github.com/roadiz/core-bundle-dev-app/commit/fae991419558849ac31a5e97b1a0d0d6ac74e859))

### Features

- Use php82 - ([e10fdd5](https://github.com/roadiz/core-bundle-dev-app/commit/e10fdd5632cb4327fcf598bfbdb32b272f9a4675))

## [2.1.49](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.48...v2.1.49) - 2023-10-20

### Bug Fixes

- Remaining merge conflict trace - ([518f940](https://github.com/roadiz/core-bundle-dev-app/commit/518f94099116a10dc9a0992809579ffafc0ebaf6))

### Features

- **(CustomForm)** Made custom-form answer email notification async. **Do not forget to define `framework.router.default_uri`.** - ([5e783c2](https://github.com/roadiz/core-bundle-dev-app/commit/5e783c21734a0c4b85f443ca844ddadc6d662049))

## [2.1.48](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.47...v2.1.48) - 2023-10-20

### Bug Fixes

- **(CustomForm)** Catch mailer transport exception when submitting custom-form answers - ([52487e3](https://github.com/roadiz/core-bundle-dev-app/commit/52487e3b1ef626a771f382d9eb5b25d75ea2d483))

### Features

- **(Document)** Added document image crop alignment control - ([51e2cdb](https://github.com/roadiz/core-bundle-dev-app/commit/51e2cdb7ea2144e91126222e242e1d1e6439ef02))
- **(Documents)** Added image crop alignment for processable documents. - ([970d4c6](https://github.com/roadiz/core-bundle-dev-app/commit/970d4c61046ef01ffb9243a9ec1b3e25e09df1ff))
- **(NodeType)** Added `attributable` node-type field to display or not nodes' attributes - ([9206664](https://github.com/roadiz/core-bundle-dev-app/commit/92066648f23ea46ea9198de18d0d26091edb36dc))

### Styling

- Moved and minified tree-add-btn - ([ab99bc6](https://github.com/roadiz/core-bundle-dev-app/commit/ab99bc6875432b3e4d474a497fcabede2076bb1e))
- Refactoring CSS vars, difference between primary and success colors - ([be5a594](https://github.com/roadiz/core-bundle-dev-app/commit/be5a5943a160f2ff95116580f77a63edf6503652))

## [2.1.47](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.46...v2.1.47) - 2023-10-09

### Bug Fixes

- **(Serializer)** Do not use `class-string` type-hint it breaks JSON serializer https://github.com/symfony/symfony/issues/47736 - ([9ffaf6e](https://github.com/roadiz/core-bundle-dev-app/commit/9ffaf6e550ac07afd9e5c9c5dba73129e3c76c3b))
- **(Solr)** Fixed fuzzy/proximity integer - ([7d72a02](https://github.com/roadiz/core-bundle-dev-app/commit/7d72a024dc61688c8c566d0d835c11240bb43e69))
- Append History state.headerData to url query-param is set - ([0a1e35c](https://github.com/roadiz/core-bundle-dev-app/commit/0a1e35cb803c72faa532d1a255338382bfc9730c))

### Features

- **(Documents)** Added inline download route to preview private PDF from backoffice. - ([0b607d2](https://github.com/roadiz/core-bundle-dev-app/commit/0b607d27ca955ee961c82d6edeb02969180b80a3))
- Configure API firewall as database-less JWT by default to ensure PreviewUser are not reloaded - ([51305e1](https://github.com/roadiz/core-bundle-dev-app/commit/51305e13b779162af68a576b16711acfbf5866b8))

## [2.1.46](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.45...v2.1.46) - 2023-09-28

### ⚠ Breaking changes

- Make sure your Solr managed-schema has a dynamic field named `*_ps` with type `location` multiValued:

```xml
<dynamicField name="*_ps" type="location" indexed="true" stored="true" multiValued="true"/>
```
- Solr search with hightlightings will output `highlighting` object with different labelled keys (`title_txt_en`, `collection_txt_en`) according to search `locale`.

### Bug Fixes

- **(EntityRepository)** Support `node.` order-by keys - ([be7c441](https://github.com/roadiz/core-bundle-dev-app/commit/be7c4413a4f292b792da4fa14d7f4d22e0dd9b24))
- **(Node)** Enforce UniqueEntity validation is used on all nodes and on UrlAlias when checking `nodeName` - ([5d7e8ae](https://github.com/roadiz/core-bundle-dev-app/commit/5d7e8aebfb91e92c0df944dbb95369ce3421095e))
- **(Rozier)** Call `off()` on undefined element - ([dd4324d](https://github.com/roadiz/core-bundle-dev-app/commit/dd4324df32e8648a7aa7967d66bf8190163be4cf))
- **(RozierBundle)** Add a second path to make RoadizRozier templates extendable with @!RoadizRozier namespace - ([9fcb20b](https://github.com/roadiz/core-bundle-dev-app/commit/9fcb20ba9cd209184f55fb0fc3e9901ef483f245))
- **(User)** Removed deprecated User salt column - ([1294167](https://github.com/roadiz/core-bundle-dev-app/commit/1294167edff39e7bedbbcbe4133f752d9b93db2b))
- Use multi-byte string methods - ([a9a5b84](https://github.com/roadiz/core-bundle-dev-app/commit/a9a5b8420492a4589fd2d88b9bc4434967e09498))
- Support reverseProxyCache host with or without protocol - ([9a170d5](https://github.com/roadiz/core-bundle-dev-app/commit/9a170d51e9ec7593bc45b71aaff4b3f5c922a2f6))

### Features

- **(AbstractAdminController)** Made AbstractAdminController getRepository method overridable - ([a46157d](https://github.com/roadiz/core-bundle-dev-app/commit/a46157dd518958c46d89a15d98100680f497fc00))
- **(AbstractAdminWithBulkController)** Made new bulkActions more easy to code, added User enable/disable bulk actions. - ([50651ea](https://github.com/roadiz/core-bundle-dev-app/commit/50651ea27960398f3373d77b9d670677951e6b93))
- **(AbstractAdminWithBulkController)** Made remove behaviour overridable. - ([a306faf](https://github.com/roadiz/core-bundle-dev-app/commit/a306fafab42408e2b3f25ef9ba36209807454596))
- **(AbstractAdminWithBulkController)** Added generic bulk-actions behaviour using `AbstractAdminWithBulkController` and `@RoadizRozier/admin/bulk_actions.html.twig` template - ([1495058](https://github.com/roadiz/core-bundle-dev-app/commit/14950586367e59606eafb057b1e2dfb22817833f))
- **(Node)** Added new `SEARCH` attribute for NodeVoter to allow non-editor to at least search nodes. - ([f713c0c](https://github.com/roadiz/core-bundle-dev-app/commit/f713c0c36b94eab1ee3a900e005920d5e2ab96d7))
- **(Solr)** Added `TreeWalkerIndexingEventSubscriber` to index node children using a TreeWalker, improved `AttributeValueIndexingSubscriber` - ([fea4ea0](https://github.com/roadiz/core-bundle-dev-app/commit/fea4ea02d4d9e7dc38ad8912a585f256c0e72bbc))
- **(Solr)** [**breaking**] Added multiple geojson point indexing - ([13041a2](https://github.com/roadiz/core-bundle-dev-app/commit/13041a2c775f3a6baf9659d328d574c21b8b4c6b))
- **(Solr)** Index integer, decimal, datetime, string and geojson fields - ([a62c29c](https://github.com/roadiz/core-bundle-dev-app/commit/a62c29c5157a58f3a09c9aa7c278e309d9531aff))
- **(Solr)** [**breaking**] Highlightings keep fields name to allow to display title with haighlighted parts, not only collection_txt - ([3ae0379](https://github.com/roadiz/core-bundle-dev-app/commit/3ae0379100940b69da32798395f117d6e51536bc))
- Added Custom forms bulk delete actions - ([25dd271](https://github.com/roadiz/core-bundle-dev-app/commit/25dd2712abfd10bbe22835a06545b4471ceee204))
- Added redirections bulk delete action - ([6652e67](https://github.com/roadiz/core-bundle-dev-app/commit/6652e67467c10af7de8f0894cb4d726577a71bd9))

### Refactor

- Send JSON form response after a fetch POST request - ([75bb3d3](https://github.com/roadiz/core-bundle-dev-app/commit/75bb3d3b0558c0f2af284e203c60c9e4f6d23df2))
- Replace all $.ajax and XHR request with window.fetch - ([0c6579e](https://github.com/roadiz/core-bundle-dev-app/commit/0c6579e0a02e62467e4a12ed65429e9412c68a89))

### Styling

- main-container height, and user-panel action button size - ([4f5f714](https://github.com/roadiz/core-bundle-dev-app/commit/4f5f7145908b97c9c3c1d59106aacd6707b2d460))
- Wrong colspan count - ([0efc2d2](https://github.com/roadiz/core-bundle-dev-app/commit/0efc2d238300dbdd20dc1f013ecf53fccec75499))
- user-image and uk-badge-mini - ([ba8236d](https://github.com/roadiz/core-bundle-dev-app/commit/ba8236d17691cc8f1a258a6593336e75ded9c50e))

## [2.1.45](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.44...v2.1.45) - 2023-09-13

### Bug Fixes

- **(EntityListManager)** Validate ordering field name before QueryBuilder rejects it - ([76cc4b4](https://github.com/roadiz/core-bundle-dev-app/commit/76cc4b427ab409d850198ae5da4091dad00a4f26))
- **(LeafletGeotagField)** Do not display a Marker if field is empty - ([9b6b27d](https://github.com/roadiz/core-bundle-dev-app/commit/9b6b27dfd3ca27e9d64be5ff2bb5711376f00352))
- Do not display children-nodes-quick-creation if no linked types - ([a826ec9](https://github.com/roadiz/core-bundle-dev-app/commit/a826ec9a3007979bca2b336d1e8938abd0c03eb8))

### Features

- Removed jQuery from LeafletGeotagField.js MultiLeafletGeotagField.js - ([6de56cf](https://github.com/roadiz/core-bundle-dev-app/commit/6de56cfafef2a2e8224729b4d5766e124f6d9482))

### Styling

- Better table style for horizontal ones - ([8c6246a](https://github.com/roadiz/core-bundle-dev-app/commit/8c6246a4e51b8129a5603f534db1d4dac5b6cd59))
- Fixed drawer nav using flexbox - ([10f772b](https://github.com/roadiz/core-bundle-dev-app/commit/10f772bd19930a148866e290d003a1fe9767ba35))
- Vanilla JS cleansing - ([37bf74b](https://github.com/roadiz/core-bundle-dev-app/commit/37bf74b65f2c01e19519b7317779e7e7905ed7d9))

## [2.1.44](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.43...v2.1.44) - 2023-09-07

### ⚠ Breaking changes

- `validateNodeAccessForRole` is deprecated, use `denyAccessUnlessGranted` or `isGranted` with one of `NodeVoter` attribute and a Node instance

### Bug Fixes

- **(Tag)** Added missing API search filter on tags relations - ([146ce90](https://github.com/roadiz/core-bundle-dev-app/commit/146ce9007ecb2464ee923e5b0c3d0c941439fb4d))

### Features

- **(Attributes)** Secure API collection and item attribute_values requests with realms - ([fd68f51](https://github.com/roadiz/core-bundle-dev-app/commit/fd68f5152f76e1ca69824db593501cb5b9c661f6))
- **(Attributes)** Added relation between Realms and Attributes and AttributeValue to secure attribute access - ([6f5f477](https://github.com/roadiz/core-bundle-dev-app/commit/6f5f477f94eaa53f4e88ec63e5844c0ce9bad2fa))
- **(Chroot)** Display node chroot on mainNodeTree instead of its children - ([b9e2f7a](https://github.com/roadiz/core-bundle-dev-app/commit/b9e2f7ad83c36e81b70e2cb31cecaea596ad21f3))
- **(NodeVoter)** [**breaking**] Added a NodeVoter and deprecated `validateNodeAccessForRole` method - ([f6de0ee](https://github.com/roadiz/core-bundle-dev-app/commit/f6de0ee867153d00f4d401b0bdcaf1f5c534ffa3))

### Styling

- Breadcrumb separator style - ([dbe4ec3](https://github.com/roadiz/core-bundle-dev-app/commit/dbe4ec3d491d67cc3dd7ecc2a106749fd3779aef))
- Removed Roadiz font and drop old browser postcss support - ([18186fa](https://github.com/roadiz/core-bundle-dev-app/commit/18186faacca8c64adb913c9cbb6764e3b9bb4f39))

## [2.1.43](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.42...v2.1.43) - 2023-09-04

### Bug Fixes

- **(UserSecurityType)** Missing CallbackTransformer on user chroot form normalization - ([0d9a1b2](https://github.com/roadiz/core-bundle-dev-app/commit/0d9a1b293a181b8952cfdd7e29c28ea157dccf06))

## [2.1.42](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.41...v2.1.42) - 2023-09-04

### Bug Fixes

- **(NodeNameChecker)** Limit generated unique nodeName to 250 chars, no matter suffix added to it - ([bb1e271](https://github.com/roadiz/core-bundle-dev-app/commit/bb1e27178cb524f74152f063e8d0105ed7df17ef))
- Duplicated translation keys - ([d108eec](https://github.com/roadiz/core-bundle-dev-app/commit/d108eeca37f2ee3eaf382f11e205d5d24032777a))
- Renamed NodeTypeField and CustomFormField defaultValues field label - ([957024b](https://github.com/roadiz/core-bundle-dev-app/commit/957024bd28517df295a38551ba760161181a2ceb))
- Fixed non-named inherited indexes - ([a43439c](https://github.com/roadiz/core-bundle-dev-app/commit/a43439c910e379afca8577a3f64b0188657ea3df))

### Features

- **(Attributes)** Added indexes on attributes values position, fallback value on default translation during Normalization - ([453708f](https://github.com/roadiz/core-bundle-dev-app/commit/453708f1e63e6d8488154dc6deb4f9be9c91060a))
- Displays parent node listing sort options if parent is a stack (hiding children) - ([48d06ce](https://github.com/roadiz/core-bundle-dev-app/commit/48d06ce9beb62e6d448fb02a7e1fb5d225a4ba9a))
- Use RangeFilter on Node' position - ([1423bf2](https://github.com/roadiz/core-bundle-dev-app/commit/1423bf245db02de23e6963bb1a8b101c7e948988))
- Added NodesSources getListingSortOptions method - ([26ff61f](https://github.com/roadiz/core-bundle-dev-app/commit/26ff61f60c8d608d02588e4ea48835786e613714))
- Added NumericFilter on node.position, added new `node_listing` serialization group - ([a73b5b2](https://github.com/roadiz/core-bundle-dev-app/commit/a73b5b20cf632dc990668916bcdc515d802079c9))

## [2.1.41](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.40...v2.1.41) - 2023-08-04

### Bug Fixes

- Do not require explicitly doctrine/dbal since issue came from doctrine/bundle - ([93321bb](https://github.com/roadiz/core-bundle-dev-app/commit/93321bb2e8ab83cb317aca9cce294f54489ca390))

## [2.1.40](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.39...v2.1.40) - 2023-08-04

### Bug Fixes

- **(NodesTags)** Added a single UUID field to prevent primary key overlap. - ([68fff41](https://github.com/roadiz/core-bundle-dev-app/commit/68fff41c9219e7e4c4b4254ecdfc1c3d119ca914))

### Features

- **(TreeWalker)** Added new tag `roadiz_core.tree_walker_definition_factory` to inject TreeWalker definitions into TreeWalkerGenerator and any BlocksAwareWebResponseOutputDataTransformerTrait - ([86e5ac6](https://github.com/roadiz/core-bundle-dev-app/commit/86e5ac6cc48662e54e69c7a1b90c4294580478f3))

## [2.1.39](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.38...v2.1.39) - 2023-08-03

### Bug Fixes

- **(Doctrine)** Do not extend `Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository` anymore due to LazyServiceEntityRepository starting `doctrine/doctrine-bundle@2.8.1` - ([ec1687c](https://github.com/roadiz/core-bundle-dev-app/commit/ec1687cc27436b08ff0ec5f73d1adb04fb23e424))

## [2.1.38](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.37...v2.1.38) - 2023-08-03

### Bug Fixes

- doctrine/dbal >=3.4.0 broke queries on inheriting class using fields from child classes. Still using NodesSources when querying on child entities and their custom fields. - ([e7d5dbe](https://github.com/roadiz/core-bundle-dev-app/commit/e7d5dbe809bc447affe2a9a811763670c90b2216))

## [2.1.37](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.36...v2.1.37) - 2023-08-03

### Features

- **(Security)** Added UserChecker to check users enabled, expired, locked or credentialExpired. Removed useless User' boolean expired and credentialsExpired fields. - ([42d4d11](https://github.com/roadiz/core-bundle-dev-app/commit/42d4d1133916ea1101872665cd3c13d2ea18175f))

## [2.1.36](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.35...v2.1.36) - 2023-08-03

### Bug Fixes

- Gathered Mysql and Postgresql database initialization in the same Migration to avoid always skipping RZ\Roadiz\Migrations\Version20201225181256 - ([af73bf4](https://github.com/roadiz/core-bundle-dev-app/commit/af73bf499c010fbc12882debcde550dcace9d7ae))

### Features

- **(OpenID)** Added new OpenID mode with `roadiz_rozier.open_id.requires_local_user` (default: true) which requires an existing Roadiz account before authenticating SSO users. - ([639e1a5](https://github.com/roadiz/core-bundle-dev-app/commit/639e1a5a90ec6d50078087db5d839ef8997da7de))

## [2.1.35](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.34...v2.1.35) - 2023-08-01

### Bug Fixes

- **(WebResponseOutputDataTransformer)** Made `WebResponseOutputDataTransformer` overrideable in projects instead of reimplementing it. - ([52fd409](https://github.com/roadiz/core-bundle-dev-app/commit/52fd4096343aa4b68d0907375a53eefc64dc3fbc))

## [2.1.34](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.33...v2.1.34) - 2023-07-31

### Bug Fixes

- **(AjaxNodeTreeController)** Fixed non-integer translationId - ([e33762f](https://github.com/roadiz/core-bundle-dev-app/commit/e33762f4931c8537425e1cb3b7995a48f87834ba))

## [2.1.33](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.32...v2.1.33) - 2023-07-31

### ⚠ Breaking changes

- `bin/console themes:migrate` command do not execute Doctrine migrations, generate NS entities and schema update. **You must version your NS\*\*\*\*.php files and migrations** to sync your app in different environments.

### Bug Fixes

- **(AjaxNodeTree)** Removed `translationId` path param from `nodesTreeAjax` route - ([d5e6fe6](https://github.com/roadiz/core-bundle-dev-app/commit/d5e6fe6333b2dc5e9aff372965adc9defb58af13))

### Features

- **(NodeType)** [**breaking**] Roadiz now generates a new Doctrine Migration for each updates on node-types and node-types fields. - ([3e1b8bb](https://github.com/roadiz/core-bundle-dev-app/commit/3e1b8bb2971be50e263f909cdc3b42a4c50f3e6d))
- **(NodeType)** NodeTypeImporter now removes extra fields from database when not present on .json files - ([c59919e](https://github.com/roadiz/core-bundle-dev-app/commit/c59919ea3183a197f895c63182d0057033960837))
- Added more OpenApi context to generated api resources - ([29c8fa3](https://github.com/roadiz/core-bundle-dev-app/commit/29c8fa310bae8b35c850435a947282335628bad5))

## [2.1.32](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.31...v2.1.32) - 2023-07-25

### Bug Fixes

- **(ApiResourceGenerator)** Do not wrap *boolean* value in quotes - ([90630c1](https://github.com/roadiz/core-bundle-dev-app/commit/90630c1cb8ac26839ef8e6cccd8a0c35ff03c0e6))

## [2.1.31](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.30...v2.1.31) - 2023-07-25

### Bug Fixes

- **(CoreBundle)** Fixed doctrine/dbal version - ([3087a38](https://github.com/roadiz/core-bundle-dev-app/commit/3087a389c3cba3e7f108623cf30c16e78e7b7fd2))

### Features

- Use `ramsey/uuid` for Webhook ID generation, doctrine/dbal removed AutoGenerated uuids - ([55f80fc](https://github.com/roadiz/core-bundle-dev-app/commit/55f80fcd25e8d76f65b56e84be25440cdf8a4a68))

## [2.1.30](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.29...v2.1.30) - 2023-07-25

### Bug Fixes

- **(CoreBundle)** Fixed doctrine/dbal dependency to 2.x due to UUID removal. Missing constraint in core-bundle. - ([9824f1f](https://github.com/roadiz/core-bundle-dev-app/commit/9824f1fd96483b573d960093bf9d012a89d9120a))

### Features

- Allowed `doctrine/dbal` 3.x - ([ba47367](https://github.com/roadiz/core-bundle-dev-app/commit/ba4736750a3f364a0b08558e5672a162f5cc8927))

## [2.1.29](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.28...v2.1.29) - 2023-07-25

### ⚠ Breaking changes

- You must migrate your `config/api_resources/*.yml` files to use new [ApiPlatform interfaces and resource YML syntax](https://api-platform.com/docs/core/upgrade-guide/#summary-of-the-changes-between-26-and-2730)

- Remove and regenerate your NS entities with `bin/console generate:nsentities` to update namespaces
- Remove and regenerate your Resource configs with `bin/console generate:api-resources`
    - If you do not want to remove existing config, [you'll have to move `itemOperations` and `collectionOperations` to single `operations` node](https://api-platform.com/docs/core/upgrade-guide/#metadata-changes) and add `class` with `ApiPlatform\Metadata\Get` or `ApiPlatform\Metadata\GetCollection`
    - Rename `iri` to `types` and wrap single values into array
    - Rename `path` to `uriTemplate`
    - Rename `normalization_context` to `normalizationContext`
    - Rename `openapi_context` to `openapiContext`
    - Move `shortName` to each `operation`
    - Rename `attributes` to `extraProperties` (for `/archives` endpoints)
    - Add `uriTemplate` for your custom endpoints (for `/archives` endpoints)
    - Prefix all named operations with `api_` to  avoid conflict with non API routes
- All filters and extensions use new interfaces
- Removed all deprecated DataTransformer and Dto classes
- Once everything is migrated changed `metadata_backward_compatibility_layer: false` in `config/packages/api_platform.yaml`

### Bug Fixes

- Fixed doctrine/dbal dependency to 2.x due to UUID removal - ([d426160](https://github.com/roadiz/core-bundle-dev-app/commit/d426160ccef31ca2ab1619fdc1654d78942b4875))

### Features

- **(ApiPlatform)** [**breaking**] Disabled `metadata_backward_compatibility_layer` and migrated all API resources, filters, extensions to new `Operation` syntax - ([f0317aa](https://github.com/roadiz/core-bundle-dev-app/commit/f0317aab253ad75011534c857e8bf9c7a70635cc))
- **(UserBundle)** Moved `/users/me` operation to `/me` to avoid conflict on User Get operation and IRI generation - ([883146e](https://github.com/roadiz/core-bundle-dev-app/commit/883146e7839d19a9a072e361b9b7baf22ae77381))
- Migrated api-platform deprecated http_cache configuration - ([4177d05](https://github.com/roadiz/core-bundle-dev-app/commit/4177d05ae2b83c996b441bd126657e3a89a4bd1e))
- Use `ramsey/uuid` for Webhook ID generation, doctrine/dbal removed AutoGenerated uuids - ([3b409d3](https://github.com/roadiz/core-bundle-dev-app/commit/3b409d39aa699d5ea22fd2b62a587548aa5e693c))
- Upgrade to rezozero/liform ^0.19 - ([d4862d6](https://github.com/roadiz/core-bundle-dev-app/commit/d4862d6cac923f52d0b43cced1cbe0da48880909))

## [2.1.28](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.27...v2.1.28) - 2023-07-19

### ⚠ Breaking changes

- Log namespace changed to `RZ\Roadiz\CoreBundle\Logger\Entity\Log`

Make sure you update `config/packages/doctrine.yaml` with:

```yaml
    orm:
        auto_generate_proxy_classes: true
        default_entity_manager: default
        entity_managers:
            # Put `logger` entity manager first to select it as default for Log entity
            logger:
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                mappings:
                    ## Just sharding EM to avoid having Logs in default EM
                    ## and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
            default:
                dql:
                    string_functions:
                        JSON_CONTAINS: Scienta\DoctrineJsonFunctions\Query\AST\Functions\Mysql\JsonContains
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                auto_mapping: true
                mappings:
                    ## Keep RoadizCoreLogger to avoid creating different migrations since we are using
                    ## the same database for both entity managers. Just sharding EM to avoid
                    ## having Logs in default EM and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
                    App:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/src/Entity'
                        prefix: 'App\Entity'
                        alias: App
	            # ...
```
- RZ\Roadiz\CoreBundle\Entity\LoginAttempt has been removed with its manager and utils

### Bug Fixes

- **(Search)** Fixed node advanced search using `__node__` prefix - ([bcb7d5d](https://github.com/roadiz/core-bundle-dev-app/commit/bcb7d5d9ad6df9e4c580bf4382dd34824ff3e7ea))

### Features

-  [**breaking**]Moved `Log` entity to a different namespace to handle with a different entity-manager and avoid flushing Log in the same transaction with other entities - ([6d2583c](https://github.com/roadiz/core-bundle-dev-app/commit/6d2583c8b6b420d743e940a50d9c1811c13392b8))
- Removed dead code `ExceptionViewer` and redondant Logger levels constants - ([f5287f6](https://github.com/roadiz/core-bundle-dev-app/commit/f5287f65e7b08a5334de6f7f8ee1ac56b814b0e2))
-  [**breaking**]Removed deprecated LoginAttempt entity, using default Symfony login throtling - ([f7e2a39](https://github.com/roadiz/core-bundle-dev-app/commit/f7e2a39bb06bf45adf9708b031889a88804e5191))

## [2.1.27](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.26...v2.1.27) - 2023-07-12

### Bug Fixes

- Missing `isTransactional` on last migration - ([5bf8833](https://github.com/roadiz/core-bundle-dev-app/commit/5bf8833cc4c7b7bd4c49a443bbb43bf99055f2ef))

## [2.1.26](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.25...v2.1.26) - 2023-07-12

### Bug Fixes

- Fixed Loggable behaviour, removed relationship between UserLogEntry and User for future entity-manager separation. - ([96d180b](https://github.com/roadiz/core-bundle-dev-app/commit/96d180b415f8e6cc379293e0e07aca8bccf2cbd3))

## [2.1.25](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.24...v2.1.25) - 2023-07-12

### Bug Fixes

- Do not display document thumbnail controls for audio, video - ([57bbc85](https://github.com/roadiz/core-bundle-dev-app/commit/57bbc85cecda42fba08900e71faa2958b74f8d81))
- Do not generate log URL when no entityId is set in log - ([997ee20](https://github.com/roadiz/core-bundle-dev-app/commit/997ee2093b1754967fc9552443f28197655c0308))

## [2.1.24](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.23...v2.1.24) - 2023-07-06

### Bug Fixes

- **(Search engine)** Do not add quotes if multi word exact query, Solr Helper already does it - ([b0aa80a](https://github.com/roadiz/core-bundle-dev-app/commit/b0aa80a139c576b5729cb8d049f9bc3e38d64f70))

## [2.1.23](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.22...v2.1.23) - 2023-07-02

### Bug Fixes

- Use FilterValidationException instead of InvalidArgumentException to generate 400 and no 500 errors - ([ca89b73](https://github.com/roadiz/core-bundle-dev-app/commit/ca89b733859a77460081f37a1d1265f7d128ae57))

## [2.1.22](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.21...v2.1.22) - 2023-06-30

### ⚠ Breaking changes

- Log entity requires a Migration that may be destructive on `log` table.

### Bug Fixes

- Do not handle node add attribute form when no attribute exists - ([db77e62](https://github.com/roadiz/core-bundle-dev-app/commit/db77e62e778495b2f87eaed35022770064c5bd3c))

### Features

- **(Log)** Made Log entity autonomous without any relationship, only loose references - ([e0dd99c](https://github.com/roadiz/core-bundle-dev-app/commit/e0dd99cffa05918ebde1c8744cfe582eaef64520))
- **(Log)** Added Twig Log extension to generate link to entities edit pages - ([471a571](https://github.com/roadiz/core-bundle-dev-app/commit/471a571144ad7a3725b0cfd1137c2968cfeccffc))
- **(Log)** [**breaking**] Added entityClass and entityId to remove hard relationship with NodesSources - ([7300cc3](https://github.com/roadiz/core-bundle-dev-app/commit/7300cc3a1d7359a996b3d3925e21a046e2437057))

## [2.1.21](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.20...v2.1.21) - 2023-06-28

### ⚠ Breaking changes

- Roadiz/models namespace root is now ./src. Change your Doctrine entities path

### Bug Fixes

- **(OpenID)** Do not register `roadiz_rozier.open_id.discovery` if `discovery_url` is not valid - ([120b6a9](https://github.com/roadiz/core-bundle-dev-app/commit/120b6a999b6635d120ce5c7ee7225b61328692b1))
- CoreBundle must not reference other bundles classes. - ([701cbf3](https://github.com/roadiz/core-bundle-dev-app/commit/701cbf3c0a7e5218032ccb3d05a837149dfbf31f))
- Fixed monorepo phpcs config standard - ([b3a1ac0](https://github.com/roadiz/core-bundle-dev-app/commit/b3a1ac0067ff61e76bf6125cfd3974b1c622cf74))
- Reached phpstan level 7 validation - ([d5c0bdc](https://github.com/roadiz/core-bundle-dev-app/commit/d5c0bdc9572d9cd95691f7b0782d705312abd2c9))

### Features

- **(ListManager)** Refactored and factorized request query-params handling - ([a6188c6](https://github.com/roadiz/core-bundle-dev-app/commit/a6188c6bea8fab24e1b5788ed69f10633a840275))
- **(TwoFactorBundle)** Added console command to disable 2FA and override users:list command - ([81cd472](https://github.com/roadiz/core-bundle-dev-app/commit/81cd4720dea1c545741147ecca7e5e80723796db))
- Added Example PageController and more phpstan fixes - ([db8cec8](https://github.com/roadiz/core-bundle-dev-app/commit/db8cec819f09718d4774cb6b93decabb5184a5dc))
-  [**breaking**]Moved Models namespace to src - ([fe0960f](https://github.com/roadiz/core-bundle-dev-app/commit/fe0960fe3a076a9618e4ea3ae67624f37bb33cb9))

## [2.1.20](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.19...v2.1.20) - 2023-06-23

### Bug Fixes

- **(Preview)** Check strict `_preview` param value (allowing `0`, `false` values to disable preview mode) - ([70b60c9](https://github.com/roadiz/core-bundle-dev-app/commit/70b60c972ed13fa1819ef3611521e9a2f6fbf459))

### Features

- **(Preview)** Added OpenAPI decorator to document `_preview` query param and JWT security - ([449c9f9](https://github.com/roadiz/core-bundle-dev-app/commit/449c9f9fcdb2114e6c13804be696d558ac7efc49))

## [2.1.19](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.18...v2.1.19) - 2023-06-23

### Bug Fixes

- **(OpenApi)** Fixed `getByPath` operation overlap with `get` by setting `id` request attribute and api_resource operation configuration - ([54a378d](https://github.com/roadiz/core-bundle-dev-app/commit/54a378d151409ef6ec8fb7cfea6b9c74e5115d44))

## [2.1.18](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.17...v2.1.18) - 2023-06-23

### Bug Fixes

- Fixed and refactored SQL search query building on Repository and Paginator levels - ([b5d320b](https://github.com/roadiz/core-bundle-dev-app/commit/b5d320b49f28ff167e6a4482090fc743bd46c186))

## [2.1.17](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.16...v2.1.17) - 2023-06-20

### Bug Fixes

- **(UI)** Changed user and menu panels size for LG breakpoint. Clear `cache.global_clearer` in CacheController and SchemaUpdater. - ([c20463e](https://github.com/roadiz/core-bundle-dev-app/commit/c20463eb2e14b8c1977a6eabe12a9380a816f37b))
- UpdateNodeTypeSchemaMessage should be handled synced to avoid Doctrine exception on refresh - ([84a611b](https://github.com/roadiz/core-bundle-dev-app/commit/84a611b17837c58d219c6f822c132b034b4420af))

### Features

- **(Redirections)** Added redirection look-up cache and CRUD events - ([a78b3d3](https://github.com/roadiz/core-bundle-dev-app/commit/a78b3d3e3a6353a5cb0c6e83df39d9fd2afb8cf6))
- **(Redirections)** Added cache adapter to look for redirection query - ([18da77c](https://github.com/roadiz/core-bundle-dev-app/commit/18da77cbb0736b6bc7424f938430f2bc3571ca00))
- Added Roadiz custom data-collector for web-profiler - ([d0e01fa](https://github.com/roadiz/core-bundle-dev-app/commit/d0e01fa885b462a8dc46fb7ef04892c840452a7e))
- Added Redirections usage count to better analyze your app routes - ([3a6a38b](https://github.com/roadiz/core-bundle-dev-app/commit/3a6a38bcaf90dbb2fe2fe36985121132018fa1ff))
- Added all Doctrine string fields explicit length and validation assert. - ([8c1d230](https://github.com/roadiz/core-bundle-dev-app/commit/8c1d23005ae79916aecdc03510e0403f123474b8))

### Refactor

- Removed dead classes - ([f9c1c8b](https://github.com/roadiz/core-bundle-dev-app/commit/f9c1c8bbfd20be1f4320085f0e05800fd2ad6963))
- Deprecated `Controller` methods to get services - ([d8d351b](https://github.com/roadiz/core-bundle-dev-app/commit/d8d351bd136a76311e4eb7f094d7262e631980e9))

## [2.1.16](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.15...v2.1.16) - 2023-06-01

### Bug Fixes

- **(LeafInterface)** Do not test exact class when setting LeafInterface parent to allow doctrine proxies. - ([56ed76d](https://github.com/roadiz/core-bundle-dev-app/commit/56ed76d401fee87813e0cbb86ac92ec130a46752))
- Do not prevent setting parent with not the same class - ([3b5996d](https://github.com/roadiz/core-bundle-dev-app/commit/3b5996dc804510bed29b5f20ef542e933f101561))

## [2.1.15](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.14...v2.1.15) - 2023-05-24

### Bug Fixes

- Allow all `gedmo/doctrine-extensions` v3 - ([0ed814b](https://github.com/roadiz/core-bundle-dev-app/commit/0ed814b1b347c6d4989acbedbb05636964687908))

## [2.1.14](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.13...v2.1.14) - 2023-05-19

### Bug Fixes

- Fixed Collection type hinting and co-variance - ([2a53d81](https://github.com/roadiz/core-bundle-dev-app/commit/2a53d81f8218e3ca584e420568e0d0c9031ac681))

## [2.1.13](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.12...v2.1.13) - 2023-05-19

### Bug Fixes

- Fixed `Collection<int, classname>` type hinting - ([3a670bb](https://github.com/roadiz/core-bundle-dev-app/commit/3a670bb093afddb4591fdd36a432afaee3d015a4))
- Fixed CustomFormAnswer class renaming `getAnswers()` to `getAnswerFields()` - ([d88a179](https://github.com/roadiz/core-bundle-dev-app/commit/d88a1795a14cbf1f58dd983199a7eed343aba6fe))

## [2.1.12](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.11...v2.1.12) - 2023-05-11

### Bug Fixes

- Add PreviewResolverInterface into NodeSourceWalkerContext to alter TreeWalker definition against preview status - ([463be2e](https://github.com/roadiz/core-bundle-dev-app/commit/463be2e43924d87f4a5b3a2ecda63ed0442b11c3))

## [2.1.11](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.10...v2.1.11) - 2023-05-05

### Bug Fixes

- **(Document)** Ignore thumbnail documents from Explorer - ([d236f1a](https://github.com/roadiz/core-bundle-dev-app/commit/d236f1af68a9a99452024748ca3c5e250800414e))
- **(Solr)** Added a new wildcardQuery to search and autocomplete at the same time - ([37746af](https://github.com/roadiz/core-bundle-dev-app/commit/37746af717f7b504d761ef7fff377f7bfc36aaad))

## [2.1.10](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.9...v2.1.10) - 2023-05-05

### Bug Fixes

- **(Rozier)** Fixed global backoffice grid when tree panel is hidden - ([4aa8a5e](https://github.com/roadiz/core-bundle-dev-app/commit/4aa8a5ec210e63f9b2835bb293000a0a11b53e76))

### Features

- **(Document)** Added DocumentPdfMessageHandler to generate thumbnail for PDF documents. - ([35241bc](https://github.com/roadiz/core-bundle-dev-app/commit/35241bcc88e17131a448f5a7f65388233a8e3d87))
- **(Rozier)** Added UserActionsMenuEvent to customize backoffice user panel menu from other bundles - ([ee5e2a6](https://github.com/roadiz/core-bundle-dev-app/commit/ee5e2a66a140ed6507dc51f88f00a50066028f80))
- **(SearchEngine)** Added `DocumentSearchQueryEvent` and `NodeSourceSearchQueryEvent` event to alter Solr select queries - ([083d2e5](https://github.com/roadiz/core-bundle-dev-app/commit/083d2e5294ff31734cd8ca78258275a8adfba6c7))
- **(TwoFactorBundle)** Added github actions - ([2bc480a](https://github.com/roadiz/core-bundle-dev-app/commit/2bc480a9d16546e681d56557cc69dd790f4c8991))
- **(TwoFactorBundle)** Added backup codes and backoffice templates - ([95db653](https://github.com/roadiz/core-bundle-dev-app/commit/95db653efaac1202268b458515967d12d179d841))
- **(TwoFactorBundle)** Added TwoFactor bundle to login to Roadiz with TOTP application - ([0953b00](https://github.com/roadiz/core-bundle-dev-app/commit/0953b0086452343d40adce79ebba65089a0090bd))
- **(UserViewer)** Removed setUser setter for single method usage - ([b7c0f75](https://github.com/roadiz/core-bundle-dev-app/commit/b7c0f75757410c6addd5e4ec7b8f8247cf339319))
- Added solarium webprofiler panel - ([2cea745](https://github.com/roadiz/core-bundle-dev-app/commit/2cea74513e4153bcdc2c8a36cc22adf4c11a77fe))

## [2.1.9](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.8...v2.1.9) - 2023-04-11

### Bug Fixes

- JoinDataTransformer must always transform to an array, even single objects - ([e17b804](https://github.com/roadiz/core-bundle-dev-app/commit/e17b804baf73ca9d827b07322a0163a952b3e5c0))

## [2.1.8](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.7...v2.1.8) - 2023-04-06

### Bug Fixes

- **(PreviewBarSubscriber)** Test if Response content is string before searching </body> tag - ([93d1897](https://github.com/roadiz/core-bundle-dev-app/commit/93d18970ba17c903c2a2feea9e787d166b5f6034))

## [2.1.7](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.6...v2.1.7) - 2023-04-04

### Bug Fixes

- **(Documents)** Prevent renaming document filename if new pathname is not available - ([13982cc](https://github.com/roadiz/core-bundle-dev-app/commit/13982cce13b1876d6f55167a40abcb456cd1e64f))
- **(EntityGenerator)** Nullable `$field->getDefaultValues()` - ([297f099](https://github.com/roadiz/core-bundle-dev-app/commit/297f099cc738272c94e88f58b060b39351e655ed))

## [2.1.6](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.5...v2.1.6) - 2023-03-23

### Bug Fixes

- Fixed AjaxNodesExplorerController search params strict typing. - ([fd38552](https://github.com/roadiz/core-bundle-dev-app/commit/fd385525f8f0ee4303cc77714c3d4207301f44a2))

### Features

- **(EntityGenerator)** Entity generator uses DefaultValuesResolverInterface to compute required ENUM fields length acording to their default values. - ([20263b6](https://github.com/roadiz/core-bundle-dev-app/commit/20263b613d57f5e918f1b0f75de9835714259250))

## [2.1.5](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.4...v2.1.5) - 2023-03-17

### Features

- Added onlyVisible optional param for TreeWalker definitions - ([abf93a8](https://github.com/roadiz/core-bundle-dev-app/commit/abf93a8866629e095fd4302d05a46443158d8b81))
- Migrate from monolithic docker image to nginx + app + worker + cron containers - ([fa8b76a](https://github.com/roadiz/core-bundle-dev-app/commit/fa8b76a6216b93bdce93716d071131c138310921))

## [2.1.4](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.3...v2.1.4) - 2023-03-15

### Bug Fixes

- **(EntityGenerator)** Fixed attributes list generator when there is only one attribute to print - ([b6139ba](https://github.com/roadiz/core-bundle-dev-app/commit/b6139ba0f339962b15d0247ab94d1aa856ec8123))

## [2.1.3](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.2...v2.1.3) - 2023-03-14

### Bug Fixes

- Fixed SolrPaginator `getLastPage` using an index starting at 1 instead of 0 - ([052f9be](https://github.com/roadiz/core-bundle-dev-app/commit/052f9be0b467bb5ea6031ef31763ec5005f63c5e))

## [2.1.2](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.1...v2.1.2) - 2023-03-14

### Bug Fixes

- Fix SolrPaginator last-page when there are no results - ([a044446](https://github.com/roadiz/core-bundle-dev-app/commit/a04444698d7b4a96a538419f840928f190054573))

### Features

- Create overrideable `createSearchResultsFromResponse` method for any AbstractSearchHandler extending class - ([b23b92f](https://github.com/roadiz/core-bundle-dev-app/commit/b23b92f9504a2130fac3455cd79d7f116fa7deba))

## [2.1.1](https://github.com/roadiz/core-bundle-dev-app/compare/v2.1.0...v2.1.1) - 2023-03-13

### ⚠ Breaking changes

- All Solr documents MUST have a idempotent ID field to ease up Solr indexing (no more need to delete previous index entry before indexing an entity).

### Features

-  [**breaking**]Rename getCompositeIdentifier to getIdempotentIdentifier and provided a fallback. - ([e8c895a](https://github.com/roadiz/core-bundle-dev-app/commit/e8c895a056dee0f2668ed8d081a2021a45490174))
- Added NodesSourcesHeadFactoryInterface for better WebResponse and CommonContent responses maintainability. - ([ed05a24](https://github.com/roadiz/core-bundle-dev-app/commit/ed05a24947da4caa5533b37190c480b0b5358bd5))
- Updated Solr indexing tags fields for multivalued strings and use composite ID for easy overriding - ([50a04af](https://github.com/roadiz/core-bundle-dev-app/commit/50a04afc913eb1a7b67cd550fc39305598c4db19))

## [2.1.0](https://github.com/roadiz/core-bundle-dev-app/compare/v2.7.9...v2.1.0) - 2023-03-06

### Bug Fixes

- **(api-platform)** Revert to api-platform/core 2.6 - ([0f3f429](https://github.com/roadiz/core-bundle-dev-app/commit/0f3f4291691dd1a40593045d51b3d5ea4f00927c))
- Missing openid package from rozier-bundle - ([2f63197](https://github.com/roadiz/core-bundle-dev-app/commit/2f63197e25ef3a4cc0efbfd67ad6cbf6d4606d8e))
- Fixed doctrine resolved entities - ([e2b038a](https://github.com/roadiz/core-bundle-dev-app/commit/e2b038aca52ead8b67cf7bab35212cdf602807e5))
- Fixed mappings App\GeneratedEntity\NSPage#usersProxy and App\Entity\PositionedPageUser#nodeSource are inconsistent with each other - ([0b8d980](https://github.com/roadiz/core-bundle-dev-app/commit/0b8d9805fa61d8559f08db1c18a9460c12836965))
- php image supervisor configuration - ([63977d2](https://github.com/roadiz/core-bundle-dev-app/commit/63977d224aaebea8c0a6fec057aca00365adb12f))

### CI/CD

- Fix newlines for multiline run commands - ([387a93c](https://github.com/roadiz/core-bundle-dev-app/commit/387a93c33bf5a5cba190a401fb1e35a5db78cda6))
- Use org secret ROADIZ_SPLIT_ACCESS_TOKEN - ([4816fb6](https://github.com/roadiz/core-bundle-dev-app/commit/4816fb630b1f0090a03ccec6cd353686a82a60ae))
- Force GITHUB_TOKEN (https://docs.github.com/en/actions/security-guides/automatic-token-authentication) - ([d0d25cd](https://github.com/roadiz/core-bundle-dev-app/commit/d0d25cd502d061155c6ff90419866c892fc12aa1))
- Invalid workflow - ([4dbc1f7](https://github.com/roadiz/core-bundle-dev-app/commit/4dbc1f7d20e63cf162bcf6fd4d400c6ca49e90b3))
- try to use auto GITHUB_TOKEN from github actions - ([e8c32fb](https://github.com/roadiz/core-bundle-dev-app/commit/e8c32fb61b2be97afc21a93cfcfa95eb7a892f18))
- Define default_branch for all packages - ([645a91b](https://github.com/roadiz/core-bundle-dev-app/commit/645a91bc8a30f0abf2bd71f06eb47cdc69bd9739))
- Do not rename GITHUB_TOKEN - ([aa93d6a](https://github.com/roadiz/core-bundle-dev-app/commit/aa93d6a789feeef45ad83c25c99f4db4b6f1d441))
- Changed username for github Actions - ([a558dbd](https://github.com/roadiz/core-bundle-dev-app/commit/a558dbdfc816d88331abec1e85156ac4ac3b0e60))

### Features

- **(Attributes)** Migration to attributes - ([21a28c8](https://github.com/roadiz/core-bundle-dev-app/commit/21a28c8ca44e374af799ff64f2d7046aa31c0c1a))
- **(Documents)** Moved private documents to a dedicated listing - ([6433842](https://github.com/roadiz/core-bundle-dev-app/commit/643384268add7d436f5f2813846a4f0f306a5ae7))
- Added sub-package code - ([9898e76](https://github.com/roadiz/core-bundle-dev-app/commit/9898e76a80327d6d0978551218f6e7bdfe47be2c))
- Moving all subpackages into monorepo, added Github Actions for splitting repositories - ([3e3f0f0](https://github.com/roadiz/core-bundle-dev-app/commit/3e3f0f090551286f59965f1469638552d702a217))
- Added all roadiz/* sub packages to lib/ folder in order to create monorepo - ([854c74d](https://github.com/roadiz/core-bundle-dev-app/commit/854c74d81632d46c37dcf4d4ba5ce0b33ab084ae))
- Dotenv for API name and description - ([0184f91](https://github.com/roadiz/core-bundle-dev-app/commit/0184f91b11751a8c7f1e3f739a1bd10e60c6c5fe))
- Added MenuLinkPathNormalizer - ([800c5c6](https://github.com/roadiz/core-bundle-dev-app/commit/800c5c6a8e91d05f3c15ec2bac54ca200244a61b))
- Added Menu and auto treeWalker generator - ([2bad3a9](https://github.com/roadiz/core-bundle-dev-app/commit/2bad3a95ea436a297910091a31816af3cec46717))
- Added flysystem font.storage - ([f639f4a](https://github.com/roadiz/core-bundle-dev-app/commit/f639f4aaea464ae74b4bf203f8fa06d101845b7b))
- Big roadiz/documents namespace refactoring - ([02dfbb5](https://github.com/roadiz/core-bundle-dev-app/commit/02dfbb547f8b5061ec09f606a4a529f69cc5a90c))
- Clone roadiz/documents lib directly in lib folder for better development process - ([85a9d93](https://github.com/roadiz/core-bundle-dev-app/commit/85a9d931a3e8deee9c455c293ff4f84c514c4b80))
- Added flysystem dependency for InterventionRequest - ([09769ca](https://github.com/roadiz/core-bundle-dev-app/commit/09769ca21fd32017164c3d3f4ed4c67798846b61))
- Added roadiz/models lib into single project structure - ([8697f7b](https://github.com/roadiz/core-bundle-dev-app/commit/8697f7b01f76f3e76f8125024c848165a6965073))
- Node types - ([6f4addc](https://github.com/roadiz/core-bundle-dev-app/commit/6f4addc0863b799f18529c60bc04db0f10753f4c))
- New RoadizFontBundle to extract domain logic from Core and make it optional - ([377384a](https://github.com/roadiz/core-bundle-dev-app/commit/377384a27b2493cf4b3444dbcdc848823c5cf1fe))
- Upgraded to API platform 2.7 and PHP 8.0 minimum - ([f56b655](https://github.com/roadiz/core-bundle-dev-app/commit/f56b65573fe7ead12812260f95c17a40d510b859))
- Added ffmpeg to docker image and populate DotEnv var - ([601b137](https://github.com/roadiz/core-bundle-dev-app/commit/601b137f87b98d785d7332c5d106d54e64762a9f))
- Added new user proxied reference field to Page node-type - ([f44edae](https://github.com/roadiz/core-bundle-dev-app/commit/f44edae8347b206c04a9121b8f0194a95a93d470))
- Use definitive archives endpoint configuration - ([a894b5a](https://github.com/roadiz/core-bundle-dev-app/commit/a894b5afa5c46c292396774f6c0c5138ebedec84))
- Moved open_id configuration from core to rozier bundle - ([7b3172c](https://github.com/roadiz/core-bundle-dev-app/commit/7b3172c29da5b45006b756ece44e941099e7e3a5))
- Added default built-in search - ([4c2d5dc](https://github.com/roadiz/core-bundle-dev-app/commit/4c2d5dcddb3274208ef58ae60e7900486f73d693))
- added nsarticle archive operation - ([a73f0bb](https://github.com/roadiz/core-bundle-dev-app/commit/a73f0bb0c0ec9cd6c3af7a28cb6d9e322661870b))
- Requires rollerworks/password-common-list - ([3b9b67c](https://github.com/roadiz/core-bundle-dev-app/commit/3b9b67c2abc1e9afd349d7c385eb3eb15467fcac))
- Use built-in symfony login throttling - ([75234a1](https://github.com/roadiz/core-bundle-dev-app/commit/75234a173dba0c2d3deb30f6660f6652f5140888))
- UserValidationRequest configuration - ([400466e](https://github.com/roadiz/core-bundle-dev-app/commit/400466ef0b7d5ebf66679bb9f5285c316902ed20))
- UserBundle configuration - ([09a670f](https://github.com/roadiz/core-bundle-dev-app/commit/09a670f7a785b082ca562780f15890a3197090b7))
- Added RoadizUserBundle configuration - ([37dbc5a](https://github.com/roadiz/core-bundle-dev-app/commit/37dbc5af2c46626b24dc4a9fb4a13f1039c67f14))
- Register RoadizUserBundle - ([5bba2bb](https://github.com/roadiz/core-bundle-dev-app/commit/5bba2bbc12f10f682b878486aeec66f6f989a71b))
- UserBundle config start - ([498fd5d](https://github.com/roadiz/core-bundle-dev-app/commit/498fd5d1a580a55ac39cd74bb715256b1cf57954))
- changed document menu - ([83e1ec1](https://github.com/roadiz/core-bundle-dev-app/commit/83e1ec1fb1959f129aa841bd885a274d86ad9b22))
- add healthcheck config and traefik - ([3676d2b](https://github.com/roadiz/core-bundle-dev-app/commit/3676d2b3db01548262a634f69a9ba54231755003))
- Added realms admin section - ([571181c](https://github.com/roadiz/core-bundle-dev-app/commit/571181c19e06e35659226e3368075de18fbc1b1a))
- Add php8.1 - ([3e4f9c7](https://github.com/roadiz/core-bundle-dev-app/commit/3e4f9c76d28bf2df23ec50eb2290459cae09e9e9))
- WebResponse as an API Resource - ([fd41c30](https://github.com/roadiz/core-bundle-dev-app/commit/fd41c3050b1277a516a2709462fe917675b088a1))
- Configure getByPath operation for each API platform resource - ([9f723de](https://github.com/roadiz/core-bundle-dev-app/commit/9f723de14948c2834a820b539422e9c0cf2ef023))
- Rate limiters for contact and custom form submissions - ([70a28f0](https://github.com/roadiz/core-bundle-dev-app/commit/70a28f0766879243729df5edf41a260644ae1eb9))
- OpenId authenticator config - ([14f36df](https://github.com/roadiz/core-bundle-dev-app/commit/14f36dfe6f9c4daefd7ac58f1eaa85d5f14a72a2))
- Added lexik_jwt_authentication - ([0cae5d0](https://github.com/roadiz/core-bundle-dev-app/commit/0cae5d044460ff40ae65091fd7a6f31ff10b9d2a))
- Env var HTTP_CACHE_SHARED_MAX_AGE - ([e543e05](https://github.com/roadiz/core-bundle-dev-app/commit/e543e0538f750ad6eef2de04fa8bdb71404fdd26))
- Better makefile - ([8f3376f](https://github.com/roadiz/core-bundle-dev-app/commit/8f3376f0fab33704eb45393cbaad617fe804321a))

### Refactor

- Updated dependencies - ([c201f15](https://github.com/roadiz/core-bundle-dev-app/commit/c201f15a2137c41c7342352ae3833c9f6fc75703))

<!-- generated by git-cliff -->
