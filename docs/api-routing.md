# SAFE-OP API routing

Canonical application API paths use the `/api/` prefix and omit the `.php` suffix. The PHP files remain the implementation entry points. The repository root `router.php` provides exact-path routing for the PHP built-in development server; it does not provide production web-server configuration.

## Route map

| Canonical path | Method | Existing PHP implementation | Legacy path retained |
|---|---|---|---|
| `/api/account/profile` | GET | `account/profile.php` | `/account/profile.php` |
| `/api/account/logout` | POST | `account/logout.php` | `/account/logout.php` |
| `/api/auth/challenge` | POST | `auth/challenge.php` | `/auth/challenge.php` |
| `/api/auth/microsoft-profile-exchange` | POST | `auth/microsoft-profile-exchange.php` | `/auth/microsoft-profile-exchange.php` |
| `/api/driver/search` | GET | `driver/search.php` | `/driver/search.php` |
| `/api/driver/get` | GET | `driver/get.php` | `/driver/get.php` |
| `/api/driver/export` | GET | `driver/export.php` | `/driver/export.php` |
| `/api/driver/profile-image` | GET | `driver/profile-image.php` | `/driver/profile-image.php` |
| `/api/driver/health-check-document` | GET | `driver/health-check-document.php` | `/driver/health-check-document.php` |
| `/api/driver-support/driver` | GET | `driver-support/driver.php` | `/driver-support/driver.php` |
| `/api/driver-support/vehicle` | GET | `driver-support/vehicle.php` | `/driver-support/vehicle.php` |
| `/api/driver-support/vehicles` | GET | `driver-support/vehicles.php` | `/driver-support/vehicles.php` |

Legacy paths remain available during consumer migration. Canonical and legacy paths reach the same PHP file. Query strings, request bodies, headers and response bytes are passed through without redirects. Each PHP entry point keeps its existing method, CORS/OPTIONS, authentication and response behavior. In particular, shared-core endpoints handle OPTIONS as before; Driver Support retains its endpoint-owned method response.

`/download/incident_report.php` is an existing empty, out-of-scope placeholder with unconfirmed consumers. The development router keeps that exact legacy path available without assigning it a new canonical route or inventing an API contract.

Unknown and non-allowlisted paths return a JSON 404 from the development router. Known paths are dispatched to their fixed implementation; the router does not build include paths from request input.

## Local development

Run from the repository root:

```sh
php -S 127.0.0.1:8000 -t . router.php
```

Use `http://127.0.0.1:8000/api/...` for canonical paths. `127.0.0.1` is loopback-only. Existing legacy paths are also routed by `router.php`.

## Production web server

Production web-server technology and deployment topology have not been confirmed. Configure the selected server to implement the route table above with exact mappings to the listed PHP entry points, preserve the original method, query string, body and relevant headers, and execute PHP through the approved PHP runtime. Do not use redirects for POST routes.

The web server must deny direct HTTP access to repository internals, including configuration, objects, middleware, tests, docs, Composer/vendor metadata, environment files, and runtime/cache storage. Only approved API entry points should be publicly reachable. Keep API contracts and endpoint-level authentication/authorization enforcement in the PHP implementations. The development `router.php` is not a substitute for production web-server access controls.
