<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use OCA\RecursosHumanos\Access\Access;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/**
 * The restricted folder (recursos-humanos#1, Nextcloud integration; #20): the team folder
 * «Recursos Humanos» the suite's Provisionador creates at Unidades/Recursos Humanos, which holds
 * the Record sheet. The app owns two of its grants: HR's cargo group's, with every permission, and
 * the Overview groups', read-only, as they write nothing. Every other group keeps the grant the
 * Provisionador or an administrator gave it, such as the directorate's cargos'.
 *
 * Nextcloud 34 has no public interface for team folders, so the groups are set through the Team
 * folders app's own FolderManager, the class its occ commands and admin page use. Without that
 * app, or without the folder, nothing here changes anything.
 */
class TeamFolder {
	public const MOUNT_POINT = 'Unidades/Recursos Humanos';
	private const APP = 'groupfolders';
	private const FOLDER_MANAGER = 'OCA\GroupFolders\Folder\FolderManager';

	public function __construct(
		private IAppManager $apps,
		private ContainerInterface $container,
		private IRootFolder $root,
		private IEventDispatcher $events,
		private ISetupManager $setup,
		private IUserManager $users,
	) {
	}

	/**
	 * Grants the folder to HR's cargo group, with every permission, and to the $overview groups,
	 * read-only, and takes it from the $dropped groups; every other group keeps its grant as it is.
	 * False when there is no such folder.
	 *
	 * @param list<string> $overview the Overview groups' ids
	 * @param list<string> $dropped the ids of the groups an administrator took out of the Overview groups
	 */
	public function keepGroups(array $overview, array $dropped = []): bool {
		if (!$this->apps->isEnabledForAnyone(self::APP)) {
			return false;
		}
		$manager = $this->container->get(self::FOLDER_MANAGER);
		$folder = null;
		foreach ($manager->getAllFolders() as $candidate) {
			$folder = $candidate->mountPoint === self::MOUNT_POINT ? $candidate : $folder;
		}
		if ($folder === null) {
			return false;
		}
		$wanted = array_fill_keys($overview, Constants::PERMISSION_READ);
		$wanted[Access::HR_OFFICER_GROUP] = Constants::PERMISSION_ALL;
		$changed = false;
		// A dropped group the app still grants, such as HR's cargo group, keeps its grant.
		foreach (array_diff($dropped, array_keys($wanted)) as $group) {
			$manager->removeApplicableGroup($folder->id, $group);
			$changed = true;
		}
		foreach ($wanted as $group => $permissions) {
			$group = (string)$group;
			if (!isset($folder->groups[$group])) {
				$manager->addApplicableGroup($folder->id, $group);
				$changed = true;
			}
			if (($folder->groups[$group]['permissions'] ?? Constants::PERMISSION_ALL) !== $permissions) {
				$manager->setGroupPermissions($folder->id, $group, $permissions);
				$changed = true;
			}
		}
		if ($changed) {
			// Nextcloud keeps each person's mounts for a while; this makes the next request read them again.
			$this->events->dispatchTyped(new InvalidateMountCacheEvent(null));
		}
		return true;
	}

	/**
	 * Writes $bytes as the file $name in the folder, found as the HR officer $writer reaches it;
	 * false when they do not. Unidades is no folder but the start of team folders' mount points,
	 * so the officer's mounts are set up whole first, and the file goes to the folder's storage,
	 * its file cache updated, as the app writes it: the file hooks, such as the activity app's,
	 * cannot find Unidades. As an upload over WebDAV does, where the storage needs a part file the
	 * bytes go to one beside the file first, which then takes its place: a download in progress ends
	 * with the file it began with. An object store needs none: the bytes go straight to the file,
	 * which keeps its file id, and so its shares and favourites.
	 */
	public function write(string $writer, string $name, string $bytes): bool {
		$user = $this->users->get($writer);
		if ($user === null) {
			return false;
		}
		$this->setup->setupForUser($user);
		try {
			$folder = $this->root->getUserFolder($writer)->get(self::MOUNT_POINT);
		} catch (NotFoundException) {
			return false;
		}
		if (!$folder instanceof Folder) {
			return false;
		}
		$storage = $folder->getStorage();
		$path = ltrim($folder->getInternalPath() . '/' . $name, '/');
		if ($storage->needsPartFile()) {
			$part = $path . '.' . bin2hex(random_bytes(4)) . '.part';
			if ($storage->file_put_contents($part, $bytes) === false || !$storage->rename($part, $path)) {
				$storage->unlink($part);
				return false;
			}
		} else {
			try {
				if ($storage->file_put_contents($path, $bytes) === false) {
					return false;
				}
			} catch (GenericFileException) {
				// An object store throws where a disk answers false; Nextcloud has logged the cause.
				return false;
			}
		}
		$storage->getUpdater()->update($path);
		return true;
	}
}
