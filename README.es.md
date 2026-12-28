# laravel-mcp-guard

Permisos declarativos por token para servidores [`laravel/mcp`](https://github.com/laravel/mcp).

`laravel/mcp` permite ocultar una tool con `shouldRegister()`, pero la comprobación se escribe a mano en cada
clase, una llamada denegada no deja rastro y no hay rate limit por token. Este paquete añade:

- **Abilities de Sanctum por tool, prompt o resource**, declaradas con un atributo PHP (o un mapa en config).
- **Ocultar, no solo rechazar**: un token sin la ability no ve la pieza en `tools/list` (ni `prompts/list`,
  `resources/list`) y no puede llamarla; el servidor responde «not found».
- **Rate limit por token** en `tools/call`, global y por tool.
- **Bitácora** de escrituras **y de intentos denegados**, mediante un evento y un canal de log.

Requiere PHP ≥ 8.3, Laravel 12 o 13 y `laravel/mcp` ^1.0.

## Instalación

Instala el paquete desde Packagist con Composer:

```bash
composer require ortamarco/laravel-mcp-guard:^0.1.1
php artisan vendor:publish --tag=mcp-guard-config   # opcional
```

Revisa el [changelog](CHANGELOG.md) antes de ejecutar `composer update`.

### Desde un clon local

Para probar cambios del paquete dentro de una aplicación, añade tu clon como repositorio `path` de Composer (ajusta la
ruta):

```bash
composer config repositories.laravel-mcp-guard path ../laravel-mcp-guard
composer require ortamarco/laravel-mcp-guard:@dev
```

### Desde la rama `main`

Para usar la rama de desarrollo, añade el repositorio de GitHub como repositorio VCS de Composer:

```bash
composer config repositories.laravel-mcp-guard vcs https://github.com/OrtaMarco/laravel-mcp-guard
composer require ortamarco/laravel-mcp-guard:dev-main
```

`dev-main` sigue una rama que se mueve: versiona tu `composer.lock` para quedarte en el commit que instalaste. Ninguna
de las dos alternativas exige bajar `minimum-stability`. Para volver a la versión de Packagist:

```bash
composer config --unset repositories.laravel-mcp-guard
composer require ortamarco/laravel-mcp-guard:^0.1.1
```

## Uso

```php
#[RequiresAbility('posts:write', 'posts:publish')]   // hacen falta todas
class PublishPost extends Tool
{
    use GuardsAbilities;   // implementa shouldRegister()
    // ...
}

Mcp::web('/mcp', MyServer::class)
    ->middleware(['auth:sanctum', 'mcp-guard:'.MyServer::class]);
```

El middleware niega por sí mismo: un `tools/call` cuyo token no tiene las abilities de la tool (atributo o mapa en
config) se responde con el mismo error JSON-RPC que laravel/mcp da a una tool inexistente (`-32602`,
`Tool [x] not found.`) y nunca llega a la tool, use o no el trait. El trait sigue siendo lo que la oculta de
`tools/list` y lo que protege prompts y resources. En un lote JSON-RPC, si alguna llamada está denegada se rechaza
el lote entero (error `-32600`) y no se ejecuta ninguna. Las tools registradas en tiempo de ejecución no se
descubren: solo las cubre el mapa `mcp-guard.abilities` (por nombre); un atributo sobre ellas solo lo aplica el trait.

El mapa `mcp-guard.abilities` en config (por `name()` de la pieza) tiene prioridad sobre el atributo.
`rate_limit.per_minute` limita por token; `rate_limit.tools` fija un tope extra por tool. Al excederlo responde
HTTP 429 con `Retry-After`; los intentos denegados también cuentan.

Cada `tools/call` denegado y cada llamada permitida a una tool sin `#[IsReadOnly]` lanza el evento
`McpCallAudited` y se escribe en el canal de log (los argumentos sensibles salen como `[redacted]`).

Por stdio (`php artisan mcp:start`) no hay ruta ni token: con `allow_local` (por defecto `true`) se confía como en
Artisan. Una petición enrutada sin usuario autenticado siempre se niega.

Limitaciones: ver la sección *Limits* del [README](README.md). Licencia MIT © Marco Orta.
