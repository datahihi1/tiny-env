# TinyEnv

**Note:** This branch is for testing purposes only. For production use, please refer to the [main branch](https://github.com/datahihi1/tiny-env.git)

A lightweight .env loader for PHP projects.

Fast, Safe, Simple — designed for small to medium projects.

### Installation

```bash
composer require datahihi1/tiny-env:dev-test
```

### Quick Start

```php
require 'vendor/autoload.php';

use Datahihi1\TinyEnv\TinyEnv;

$env = new TinyEnv(__DIR__);
$env->load();

echo env('DB_HOST', 'localhost');
```

.env file:

```env
DB_HOST=127.0.0.1
DB_PORT=3306
```

### Features
#### 1. load() – Standard load
```php
$env->load();                           // Load all
$env->load(specificKeys: ['DB_HOST']);  // Load specific keys
$env->load([], forceReload: true);      // Force reload (overwrite existing values)
$env->load([], noFile: true);           // Load without requiring .env file to exist
```

#### 2. Fast load
```php
$env = new TinyEnv(__DIR__, true);
```

#### 3. Multiple .env files
```php
$env->envfiles(['.env', '.env.production', '.env.local']); // Load in order, pre-declaration file has the highest priority by default (.env > .env.production > .env.local)
$env->envfiles(['.env.production', '.env.local'], prioritizeEnv: true); // Prioritize .env file by loading it first, allows overwriting other files
```

#### Populate Superglobals
```php
$env = new TinyEnv(__DIR__); // By default, superglobals are NOT populated to avoid unintended side effects. Enable them explicitly:
$env->populateSuperglobals(); // Enable $_ENV population
$env->populateServerglobals(); // Enable $_SERVER population
$env->populateProcessEnv(); // Enable putenv()/getenv() population
$env->load();
```

`fastLoad` only performs the initial load immediately; it does not populate `$_ENV`, `$_SERVER`, or the process environment unless you opt in explicitly.

#### Getting Values
```php
echo env('NAME');                // Get value
echo env('NOT_FOUND', 'backup'); // With default
print_r(env());                  // Get all (in .env file)
```

### Data Types

Unquoted values are converted to one of 4 types: `string`, `int`, `bool` or `null`. Quoted values are always strings.

```env
NUMBER=4          # int 4
NOT_NUMBER="4"    # string "4"
NOT_NUMBER2=4.1   # string "4.1" (no float type)
BIG=9223372036854775808 # string (greater than PHP_INT_MAX on 64-bit)
BOOL=true         # bool true
NOT_BOOL="true"   # string "true"
NULL=             # null
NOT_NULL=''       # string ""
```

- **int**: plain decimal integers from `PHP_INT_MIN` to `PHP_INT_MAX`. Out-of-range numbers and forms such as `0123`, `+4` or `1e3` stay strings, so no digits are lost.
- **bool**: `true` / `false`, case-insensitive. `yes`, `no`, `on`, `off` stay strings.
- **null**: only an empty unquoted value. The word `null` stays the string `"null"`.
- Types are detected after interpolation: with `A=4`, `B=${A}` is int `4` and `B="${A}"` is string `"4"`.
- `$_ENV` and `$_SERVER` receive the typed values when enabled; `getenv()` always returns strings.
- `env('KEY', 'default')` returns the default only if `KEY` is not defined. `KEY=` is defined, so it returns `null`.

### Validation

Using [tiny-env-validator](https://github.com/datahihi1/tiny-env-validator.git)

### Examples

Examples are located in the `examples` directory for quick reference.

### Variable Interpolation

TinyEnv supports shell-style interpolation inside .env values:

```env
DB_HOST=localhost
DB_PORT=3306
DB_URL=${DB_HOST}:${DB_PORT}

USER_NAME=
USER=${USER_NAME:-guest}   # default if unset or empty
ALT_USER=${USER_NAME-guest} # default if unset only
REQUIRED=${MISSING?Missing variable MISSING}
```

Result:
```bash
DB_URL="localhost:3306"

USER="guest" (because USER_NAME is empty)

ALT_USER=null (because USER_NAME exists but empty)

REQUIRED → throws Exception
```

**Notes**
>
> - Comments start with `#`.
> - Variable names: `A-Z`, `0-9`, `_`.
> - Spaces around `=` still valid but not recommended.
> - Surrounding single or double quotes are removed, and the value is kept as a string. See [Data Types](#data-types).

### Run Tests

#### PHPUnit:

1. With PHPUnit installed globally:
```bash
phpunit --colors=always tests
```

2. With PHPUnit via Composer:
```bash
vendor/bin/phpunit --colors=always tests
```

3. With PHPUnit via PHAR:
```bash
/path/to/phpunit.phar --colors=always tests
```

#### PHPStan:

1. With PHPStan installed globally:

```bash
phpstan analyse src --level=max
```

2. With PHPStan via Composer:
```bash
vendor/bin/phpstan analyse src --level=max
```

3. With PHPStan via PHAR:
```bash
/path/to/phpstan.phar analyse src --level=max
```