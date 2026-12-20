## [8.17.2](https://github.com/ivancarlosti/domainsolutions/compare/v8.17.1...v8.17.2) (2026-12-20)

## [8.17.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.17.0...v8.17.1) (2026-12-17)

# [8.17.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.16.0...v8.17.0) (2026-12-14)


### Features

* **docker:** support configurable HTTP port and host networking ([11c04f4](https://github.com/ivancarlosti/domainsolutions/commit/11c04f4caa2410522c718026723a6f333ebfabe2))

# [8.16.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.15.0...v8.16.0) (2026-12-14)


### Features

* **rdap:** add concurrency protection and response caching ([d41e330](https://github.com/ivancarlosti/domainsolutions/commit/d41e330e81e06df34aa6aee3c403fd647c5e97dc))
* **tools:** add IPv6 family selection, DNSSEC and DNS status detail ([2af0d24](https://github.com/ivancarlosti/domainsolutions/commit/2af0d24782fd38c361ee17dc9ada49fbf535ef87))

# [8.15.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.14.0...v8.15.0) (2026-12-07)


### Features

* **registrars:** add background sync queue and live sortable table ([c9d4dc7](https://github.com/ivancarlosti/domainsolutions/commit/c9d4dc711606e3393c80df48e4ff1c17df65b68f))

# [8.14.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.13.1...v8.14.0) (2026-12-07)


### Features

* **registrar:** make Registro.br RDAP lookup delay configurable ([81664e9](https://github.com/ivancarlosti/domainsolutions/commit/81664e977d5a88e89e94bc108d3d890b6804334b))

## [8.13.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.13.0...v8.13.1) (2026-12-07)


### Bug Fixes

* **registrar:** persist RDAP verification incrementally and handle rate limits ([14ff760](https://github.com/ivancarlosti/domainsolutions/commit/14ff7603d9a48adec9bf83994f26d8bbb57c463a))

# [8.13.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.12.1...v8.13.0) (2026-12-06)


### Features

* **nicbr:** throttle RDAP ownership lookups to one domain every two seconds ([23f2dac](https://github.com/ivancarlosti/domainsolutions/commit/23f2dac59c56614d5ae1a3c5f616736d3c7d8a82))

## [8.12.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.12.0...v8.12.1) (2026-12-06)

# [8.12.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.11.0...v8.12.0) (2026-12-06)


### Features

* **registrars:** support batch Registro.br domain entry and streamline manual panel ([38c5163](https://github.com/ivancarlosti/domainsolutions/commit/38c5163804a71880fbb1e76865c18c00425302e8))

# [8.11.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.10.0...v8.11.0) (2026-12-06)


### Features

* **registrars:** add NIC.BR manual domains and interval-based automatic sync ([2129259](https://github.com/ivancarlosti/domainsolutions/commit/21292593aa7bbd6cac61cafef5fe8249bdb32d76))

# [8.10.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.9.0...v8.10.0) (2026-12-06)


### Features

* **security:** add trusted proxy hops and CIDR support for client IP resolution ([e24b899](https://github.com/ivancarlosti/domainsolutions/commit/e24b899e2c433db7bf6d56bc0a14dfc4dadc3db6))

# [8.9.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.8.1...v8.9.0) (2026-12-02)


### Features

* **toolbox:** add pure-PHP network toolbox and REST API ([b56a7bc](https://github.com/ivancarlosti/domainsolutions/commit/b56a7bcae52a92aec2f66dd3f354a4112b243f4d))

## [8.8.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.8.0...v8.8.1) (2026-12-01)

# [8.8.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.7.0...v8.8.0) (2026-12-01)


### Features

* **registrar:** add AWS Route 53 Domains registrar provider ([1041fad](https://github.com/ivancarlosti/domainsolutions/commit/1041fadf9a4af74586e0562b12fa1b96cd4f4c60))

# [8.7.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.6.0...v8.7.0) (2026-12-01)


### Features

* **opensrs:** fall back to expiredate listing on 415 ([66db388](https://github.com/ivancarlosti/domainsolutions/commit/66db3887399ac60181d3c099d5d0816f9488c040))

# [8.6.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.5.1...v8.6.0) (2026-12-01)


### Bug Fixes

* **registrars:** read ENOM tokens/GetDomains and OpenProvider data.results ([3e22265](https://github.com/ivancarlosti/domainsolutions/commit/3e22265b6bc69e7e59cd2e3bb2bfad14ac549699))


### Features

* **registrars:** add ENOM and OpenProvider diagnostic probes ([8f9b4e8](https://github.com/ivancarlosti/domainsolutions/commit/8f9b4e840cac69091a922fac48feca54461559b7))

## [8.5.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.5.0...v8.5.1) (2026-12-01)

# [8.5.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.4.0...v8.5.0) (2026-11-30)


### Features

* **opensrs-probe:** --expect asserts a signature and blocks a mismatching send ([cec5887](https://github.com/ivancarlosti/domainsolutions/commit/cec5887c63192bfaff4cdfedefb767721eb2a7e9))

# [8.4.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.3.1...v8.4.0) (2026-11-30)


### Features

* **opensrs:** build both envelope layouts so signatures are reproducible ([bbb3d0e](https://github.com/ivancarlosti/domainsolutions/commit/bbb3d0e22343581d33505671817528e8f5cef347))

## [8.3.1](https://github.com/ivancarlosti/domainsolutions/compare/v8.3.0...v8.3.1) (2026-11-30)

# [8.3.0](https://github.com/ivancarlosti/domainsolutions/compare/v8.2.6...v8.3.0) (2026-11-30)


### Features

* **opensrs:** prove the plain-key XCP signature ([2816940](https://github.com/ivancarlosti/domainsolutions/commit/28169403aa3ca9bc9507504aab8d21a2ec41f851))

## [8.2.6](https://github.com/ivancarlosti/domainsolutions/compare/v8.2.5...v8.2.6) (2026-11-30)


### Bug Fixes

* **opensrs:** trim credentials and explain XCP authentication failures ([5139a71](https://github.com/ivancarlosti/domainsolutions/commit/5139a714d525586d8a827970a84882097999a7c3))

## [8.2.5](https://github.com/ivancarlosti/domainsolutions/compare/v8.2.4...v8.2.5) (2026-11-30)


### Bug Fixes

* **opensrs:** use live RWI endpoint and correct XCP domain list call ([87b8c3f](https://github.com/ivancarlosti/domainsolutions/commit/87b8c3f51e299557570c6396cc29295631a0e9c8))

## [8.2.4](https://github.com/ivancarlosti/domainsolutions/compare/v8.2.3...v8.2.4) (2026-11-30)
