<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Nikolaus Demmel <nikolaus@nikolaus-demmel.de>
 *
 * @author Nikolaus Demmel <nikolaus@nikolaus-demmel.de>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace OCA\UserVO\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Add user_vo_login_backoff: short-lived login limits during VereinOnline
 * outages (see LoginBackoffStore), used when the server has no memcache.
 */
class Version1008Date20261223000000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('user_vo_login_backoff')) {
			return null;
		}

		$table = $schema->createTable('user_vo_login_backoff');
		$table->addColumn('backoff_key', Types::STRING, [
			'notnull' => true,
			'length' => 128,
		]);
		$table->addColumn('backoff_value', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('expires_at', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
			'comment' => 'Unix timestamp',
		]);
		$table->setPrimaryKey(['backoff_key']);
		$table->addIndex(['expires_at'], 'user_vo_backoff_expires');
		$output->info('Created table user_vo_login_backoff');

		return $schema;
	}
}
