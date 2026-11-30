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
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/**
 * The restricted folder (recursos-humanos#1, Nextcloud integration; #20): the team folder
 * «Recursos Humanos» the suite's Provisionador creates at Unidades/Recursos Humanos, which holds
 * the Record sheet. Only HR's cargo group and the Overview groups open it: HR's with every
 * permission, the Overview groups read-only, as they write nothing.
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
	 * Gives the folder to HR's cargo group and the $overview groups alone; false when there is no
	 * such folder.
	 *
	 * @param list<string> $overview the Overview groups' ids
	 */
	public function keepGroups(array $overview): bool {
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
		foreach (array_keys($folder->groups) as $group) {
			if (!isset($wanted[(string)$group])) {
				$manager->removeApplicableGroup($folder->id, (string)$group);
				$changed = true;
			}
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
	 * cannot find Unidades.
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
		if ($storage->file_put_contents($path, $bytes) === false) {
			return false;
		}
		$storage->getUpdater()->update($path);
		return true;
	}
}
