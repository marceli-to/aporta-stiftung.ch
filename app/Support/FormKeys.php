<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Personal access codes for the application form, kept in
 * storage/app/key.json as [{ password, token, used }, ...].
 *
 * A visitor enters the password at the gate and gets the token back; the
 * SPA sends the token with the submit. The code is spent on the first
 * successful submit (used = true), so a forwarded link cannot be used twice.
 */
class FormKeys
{
	private const FILE = 'key.json';

	/** Token for an unused password, or null. */
	public function tokenForPassword($password): ?string
	{
		if (!is_string($password) || $password === '') {
			return null;
		}

		foreach ($this->read() as $entry) {
			if (isset($entry['password'], $entry['token'])
				&& hash_equals((string) $entry['password'], $password)
				&& empty($entry['used'])) {
				return (string) $entry['token'];
			}
		}

		return null;
	}

	/** Whether the token belongs to a code that has not been spent yet. */
	public function isUnusedToken($token): bool
	{
		return $this->findIndex($this->read(), $token) !== null;
	}

	/**
	 * Spend the code behind the token. Returns false when the token is
	 * unknown or already spent. The file is locked for the read-modify-write
	 * so two simultaneous submits with the same code cannot both pass.
	 */
	public function consume($token): bool
	{
		return (bool) $this->update(function (array &$keys) use ($token) {
			$index = $this->findIndex($keys, $token);
			if ($index === null) {
				return false;
			}

			$keys[$index]['used'] = true;
			$keys[$index]['used_at'] = now()->toIso8601String();

			return true;
		});
	}

	/**
	 * Mark the given passwords as spent, e.g. codes used before single use
	 * was enforced. Returns the passwords sorted into marked (spent now),
	 * already (spent before) and unknown (not in the file). With $dryRun the
	 * file is left alone. A backup of the file is written before any change.
	 */
	public function markPasswordsUsed(array $passwords, bool $dryRun = false): ?array
	{
		$passwords = array_values(array_unique(array_filter(
			array_map(fn ($p) => trim((string) $p), $passwords),
			fn ($p) => $p !== ''
		)));

		return $this->update(function (array &$keys) use ($passwords, $dryRun) {
			$result = ['marked' => [], 'already' => [], 'unknown' => []];

			foreach ($passwords as $password) {
				$index = null;
				foreach ($keys as $i => $entry) {
					if (isset($entry['password']) && hash_equals((string) $entry['password'], $password)) {
						$index = $i;
						break;
					}
				}

				if ($index === null) {
					$result['unknown'][] = $password;
				} elseif (!empty($keys[$index]['used'])) {
					$result['already'][] = $password;
				} else {
					$result['marked'][] = $password;
					if (!$dryRun) {
						$keys[$index]['used'] = true;
						$keys[$index]['used_at'] = now()->toIso8601String();
					}
				}
			}

			if (!$dryRun && $result['marked']) {
				$result['backup'] = $this->backup();
			}

			return $result;
		});
	}

	/**
	 * Run $change on the decoded keys while holding an exclusive lock on the
	 * file, and write them back if they changed. Returns what $change
	 * returns, or null when the file cannot be opened or locked.
	 */
	private function update(callable $change)
	{
		$path = Storage::disk('local')->path(self::FILE);
		$handle = @fopen($path, 'c+');
		if ($handle === false) {
			return null;
		}

		try {
			if (!flock($handle, LOCK_EX)) {
				return null;
			}

			$keys = json_decode(stream_get_contents($handle), true);
			$keys = is_array($keys) ? $keys : [];
			$before = $keys;

			$result = $change($keys);

			if ($keys !== $before) {
				ftruncate($handle, 0);
				rewind($handle);
				fwrite($handle, json_encode($keys, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
				fflush($handle);
			}

			return $result;
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/** Copy the key file aside (called under the lock, before writing). */
	private function backup(): string
	{
		$name = self::FILE . '.bak-' . now()->format('Ymd-His');
		$disk = Storage::disk('local');
		$disk->put($name, $disk->get(self::FILE));

		return $name;
	}

	private function findIndex(array $keys, $token): ?int
	{
		if (!is_string($token) || $token === '') {
			return null;
		}

		foreach ($keys as $i => $entry) {
			if (isset($entry['token'])
				&& hash_equals((string) $entry['token'], $token)
				&& empty($entry['used'])) {
				return $i;
			}
		}

		return null;
	}

	private function read(): array
	{
		$disk = Storage::disk('local');
		if (!$disk->exists(self::FILE)) {
			return [];
		}

		$keys = json_decode($disk->get(self::FILE), true);

		return is_array($keys) ? $keys : [];
	}
}
