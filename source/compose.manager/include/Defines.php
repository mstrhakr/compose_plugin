<?php
require_once("/usr/local/emhttp/plugins/dynamix/include/Wrappers.php");

function locate_compose_root($name)
{
    $cfg = parse_plugin_cfg($name);
    return $cfg['PROJECTS_FOLDER'] ?? "/boot/config/plugins/compose.manager/projects";
}

$plugin_root = "/usr/local/emhttp/plugins/compose.manager/";
$socket_name = "compose_manager_action";
$sName = "compose.manager";
$docker_label_managed = "net.unraid.docker.managed";
$docker_label_icon = "net.unraid.docker.icon";
$docker_label_webui = "net.unraid.docker.webui";
$docker_label_shell = "net.unraid.docker.shell";
$docker_label_managed_name = "composeman";
$compose_root = locate_compose_root($sName);

// Centralised file-path constants — avoid scattering identical literals
// Each constant is guarded with defined() so the test bootstrap can pre-define them
// to writable temp paths (CI environments lack /boot and /var/lib/docker).
defined('COMPOSE_UPDATE_STATUS_FILE') || define('COMPOSE_UPDATE_STATUS_FILE', '/boot/config/plugins/compose.manager/update-status.json');
defined('COMPOSE_CONTAINER_CACHE_FILE') || define('COMPOSE_CONTAINER_CACHE_FILE', '/boot/config/plugins/compose.manager/containers.cache.json');
defined('COMPOSE_STACK_ORDER_FILE')   || define('COMPOSE_STACK_ORDER_FILE',   '/boot/config/plugins/compose.manager/stack-order.json');
defined('UNRAID_UPDATE_STATUS_FILE')  || define('UNRAID_UPDATE_STATUS_FILE',  '/var/lib/docker/unraid-update-status.json');
defined('PENDING_RECHECK_FILE')       || define('PENDING_RECHECK_FILE',       '/boot/config/plugins/compose.manager/pending-recheck.json');
defined('COMPOSE_TTYD_SOCKET_DIR')    || define('COMPOSE_TTYD_SOCKET_DIR',    '/var/tmp');
defined('COMPOSE_ICON_NORMALIZE_DIR') || define('COMPOSE_ICON_NORMALIZE_DIR', '/var/tmp/compose-icon-normalize');
defined('COMPOSE_ICON_CACHE_DIR')     || define('COMPOSE_ICON_CACHE_DIR',     '/boot/config/plugins/compose.manager/icon-cache');
defined('COMPOSE_RESVG_BIN')          || define('COMPOSE_RESVG_BIN',          '/usr/local/emhttp/plugins/compose.manager/bin/resvg');
defined('COMPOSE_DM_ICON_RAM_DIR')     || define('COMPOSE_DM_ICON_RAM_DIR',     '/usr/local/emhttp/state/plugins/dynamix.docker.manager/images');
defined('COMPOSE_DM_ICON_PERSIST_DIR') || define('COMPOSE_DM_ICON_PERSIST_DIR', '/var/lib/docker/unraid/images');
defined('COMPOSE_DM_WEBUI_INFO_FILE')  || define('COMPOSE_DM_WEBUI_INFO_FILE',  '/usr/local/emhttp/state/plugins/dynamix.docker.manager/docker.json');
defined('COMPOSE_DOCKER_LABEL_ICON')   || define('COMPOSE_DOCKER_LABEL_ICON',   'net.unraid.docker.icon');
defined('COMPOSE_CREDENTIAL_VAULT_FILE') || define('COMPOSE_CREDENTIAL_VAULT_FILE', '/boot/config/plugins/compose.manager/credentials.vault');
defined('COMPOSE_CREDENTIAL_KEY_FILE') || define('COMPOSE_CREDENTIAL_KEY_FILE', '/boot/config/plugins/compose.manager/credentials.key');
defined('COMPOSE_DOCKER_CONFIG_DIR') || define('COMPOSE_DOCKER_CONFIG_DIR', '/var/tmp/compose-manager-docker-config');
defined('COMPOSE_GITHUB_DEVICE_DIR') || define('COMPOSE_GITHUB_DEVICE_DIR', '/var/tmp/compose-manager-github-device');
// Git-backed stacks: where Unraid reports the array state and the live mounts,
// and the folder under which disks, pools and shares are mounted.
defined('COMPOSE_UNRAID_VAR_INI') || define('COMPOSE_UNRAID_VAR_INI', '/var/local/emhttp/var.ini');
defined('COMPOSE_MOUNTS_FILE') || define('COMPOSE_MOUNTS_FILE', '/proc/self/mounts');
defined('COMPOSE_GIT_MNT_DIR') || define('COMPOSE_GIT_MNT_DIR', '/mnt');
defined('COMPOSE_GIT_HOME_DIR') || define('COMPOSE_GIT_HOME_DIR', '/var/tmp/compose-manager-git-home');
// Short-lived files that hand a git stack's credential to git for one run (in RAM, emptied at reboot).
defined('COMPOSE_GIT_CREDENTIAL_DIR') || define('COMPOSE_GIT_CREDENTIAL_DIR', '/var/tmp/compose-manager-git-credentials');
defined('COMPOSE_GIT_DEFAULT_CLONES_ROOT') || define('COMPOSE_GIT_DEFAULT_CLONES_ROOT', '/mnt/user/appdata/compose.manager/git');
// The docker CLI (the git deploy checks run it; tests point this at a scripted stand-in).
defined('COMPOSE_DOCKER_BIN') || define('COMPOSE_DOCKER_BIN', 'docker');
// compose.sh's per-stack lock files (its LOCK_DIR), which compose-git takes too.
defined('COMPOSE_LOCK_DIR') || define('COMPOSE_LOCK_DIR', '/var/run/compose.manager');
// Receipts and output of the commands started from the web UI. Not in /tmp: a container that
// maps all of /tmp can change the owner of everything in it.
defined('COMPOSE_UI_OPERATION_DIR') || define('COMPOSE_UI_OPERATION_DIR', '/var/tmp/compose-manager-ui-operations');

/**
 * Reserved filename at the compose root level used by the plugin installer
 * to track migration state. Must be skipped when enumerating project folders.
 */
define('COMPOSE_ROOT_VERSION_FILE', 'version');

/**
 * Compose file names in priority order per the Docker Compose spec.
 * @see https://docs.docker.com/compose/intro/compose-application-model/#the-compose-file
 */
define('COMPOSE_FILE_NAMES', [
    'compose.yaml',
    'compose.yml',
    'docker-compose.yaml',
    'docker-compose.yml',
]);
