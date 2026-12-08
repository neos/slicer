<?php
declare(strict_types=1);

if (count($argv) !== 2) {
    echo 'Usage: slicer.php \'payload as JSON\'' . PHP_EOL;
    exit(1);
}
$slicer = new Slicer(__DIR__ . '/config.json');
$slicer->run($argv[1]);

class Slicer
{
    protected array $configuration = [];

    protected string $projectWorkingDirectory;

    public function __construct(string $configurationPathAndFilename)
    {
        if (!file_exists($configurationPathAndFilename)) {
            echo 'Skipping request (config.json does not exist)' . PHP_EOL;
            exit(1);
        }

        try {
            $this->configuration = json_decode(file_get_contents($configurationPathAndFilename), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            echo sprintf('Error parsing configuration: %s', $e->getMessage()) . PHP_EOL;
            exit(1);
        }
        if (json_last_error() !== JSON_ERROR_NONE) {
            echo 'Error parsing configuration: ' . json_last_error_msg() . PHP_EOL;
            exit(1);
        }
    }

    public function run(string $payload): void
    {
        $this->assertToolchain();

        [$projectConfiguration] = $this->processPayload($payload);

        $this->updateRepository($projectConfiguration);
        $this->split($projectConfiguration);
    }

    /**
     * git-filter-repo does not produce identical hashes across versions, and neither
     * does the underlying git fast-export/fast-import. To keep the hashes of already
     * published versions stable, refuse to run with an unexpected toolchain.
     *
     * Configure the expected versions via "expectedToolVersions" in config.json:
     *
     *   "expectedToolVersions": {"git-filter-repo": "2.47.0", "git": "2.47.x"}
     *
     * Both keys are optional, an omitted key is not checked. A trailing ".x"
     * in a git version acts as a wildcard for the last segment (feature releases
     * must not change fast-export output, maintenance releases must be safe).
     *
     * @return void
     */
    protected function assertToolchain(): void
    {
        $expectedVersions = $this->configuration['expectedToolVersions'] ?? [];

        if (isset($expectedVersions['git-filter-repo'])) {
            [$exitCode, $output] = $this->execute('git-filter-repo --version', false);
            $actualVersion = trim($output[0] ?? '');
            if ($exitCode !== 0 || $actualVersion !== $expectedVersions['git-filter-repo']) {
                echo sprintf(
                    'ERROR: git-filter-repo version mismatch, expected %s, got %s. ' .
                    'Different versions produce different commit hashes, aborting instead of breaking published versions.' . PHP_EOL,
                    $expectedVersions['git-filter-repo'],
                    $actualVersion !== '' ? $actualVersion : 'unknown'
                );
                exit(1);
            }
        }

        if (isset($expectedVersions['git'])) {
            [, $output] = $this->execute('git --version');
            preg_match('/(\d+\.\d+(?:\.\d+)?)/', implode(' ', $output), $matches);
            $actualVersion = $matches[1] ?? 'unknown';
            $expectedVersion = $expectedVersions['git'];
            $matchesExpectation = $actualVersion === $expectedVersion
                || (substr($expectedVersion, -2) === '.x'
                    && strpos($actualVersion, substr($expectedVersion, 0, -2) . '.') === 0);
            if (!$matchesExpectation) {
                echo sprintf(
                    'ERROR: git version mismatch, expected %s, got %s. ' .
                    'Different versions can produce different commit hashes, aborting instead of breaking published versions.' . PHP_EOL,
                    $expectedVersion,
                    $actualVersion
                );
                exit(1);
            }
        }
    }

    protected function processPayload(string $payload): array
    {
        $parsedPayload = $this->parsePayload($payload);

        $projectName = null;
        $projectConfiguration = [];
        foreach ($this->configuration['projects'] as $potentialProjectName => $projectConfiguration) {
            if ($projectConfiguration['url'] === $parsedPayload['repository']['clone_url']) {
                $projectName = $potentialProjectName;
                break;
            }
        }
        if ($projectName === null || $projectConfiguration === []) {
            echo sprintf('Skipping request for URL %s (not configured)', $parsedPayload['repository']['clone_url']) . PHP_EOL;
            exit(0);
        }

        $this->projectWorkingDirectory = __DIR__ . '/' . $this->configuration['working-directory'] . '/' . $projectName;
        if (file_exists($this->projectWorkingDirectory)) {
            $this->execute(sprintf('rm -rf %s', escapeshellarg($this->projectWorkingDirectory)));
        }

        echo sprintf('Creating working directory (%s)', $this->projectWorkingDirectory) . PHP_EOL;
        if (!mkdir($concurrentDirectory = $this->projectWorkingDirectory, 0750, true) && !is_dir($concurrentDirectory)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
        }

        return [$projectConfiguration];
    }

    protected function parsePayload(string $payload): array
    {
        try {
            $parsedPayload = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            echo sprintf('Skipping request (could not decode payload: %s)', $e->getMessage()) . PHP_EOL;
            exit(1);
        }

        if (json_last_error() !== JSON_ERROR_NONE) {
            echo sprintf('Skipping request (could not decode payload: %s)', json_last_error_msg()) . PHP_EOL;
            exit(1);
        }

        if (!is_array($parsedPayload)) {
            echo 'Skipping request (unexpected payload)' . PHP_EOL;
            exit(1);
        }

        foreach (['repository'] as $expectedKey) {
            if (array_key_exists($expectedKey, $parsedPayload) === false) {
                echo sprintf('Skipping request (key %s missing in payload)', $expectedKey) . PHP_EOL;
                exit(1);
            }
        }

        return $parsedPayload;
    }

    protected function updateRepository(array $project): void
    {
        $repositoryUrl = $project['repository-url'] ?? $project['url'];

        echo sprintf('Cloning %s', $repositoryUrl) . PHP_EOL;
        $gitCommand = 'git clone --bare %s .';

        chdir($this->projectWorkingDirectory);
        $this->execute(sprintf($gitCommand, escapeshellarg($repositoryUrl)));
    }

    protected function split(array $project): void
    {
        chdir($this->projectWorkingDirectory);
        chdir('../');

        foreach ($project['splits'] as $prefix => $config) {
            if (!isset($config['folders'])) {
                echo sprintf('Missing "folders" configuration for split "%s", skipping as there is nothing to split...', $prefix);
                continue;
            }
            $splitDirectory = $this->projectWorkingDirectory . '/../split-' . $prefix;
            $this->execute(sprintf('cp -r %s %s', escapeshellarg($this->projectWorkingDirectory), escapeshellarg($splitDirectory)), false);
            chdir($splitDirectory);

            echo sprintf('Splitting %s', $prefix) . PHP_EOL;

            $command = $this->buildFilterRepoCommand($config['folders'], $config['additionalHistoryFolders'] ?? []);
            [$splitResultCode, $output] = $this->execute($command);

            if ($splitResultCode !== 0) {
                echo sprintf('ERROR in split, no push executed! Output: ' . PHP_EOL . PHP_EOL . $output);
                continue;
            }

            if (!isset($config['repository'])) {
                echo 'Cannot push split as no repository was configured.' . PHP_EOL;
                continue;
            }
            $this->push($config['repository']);
            $this->notifyPackagist($config['repository']);

            echo sprintf('Removing split directory "%s" after successful split and push', $splitDirectory);

            chdir('../');
            $this->execute(sprintf('rm -rf %s', escapeshellarg($splitDirectory)), true);
        }
    }

    /**
     * @param string[] $foldersToSplitToRoot
     * @param string[] $foldersToObserveCommitsIn
     * @return string
     */
    protected function buildFilterRepoCommand(array $foldersToSplitToRoot, array $foldersToObserveCommitsIn): string
    {
        $command = 'git-filter-repo';

        /**
         * These will be moved to top level of the split repo
         */
        foreach ($foldersToSplitToRoot as $folderNameToSplit) {
            $command .= sprintf(' --subdirectory-filter %s', escapeshellarg($folderNameToSplit));
        }

        /**
         * These will only be scanned for commits but files will remain in there, workaround for
         * "File renaming caused colliding pathnames" errors happening in some renamed folders.
         */
        foreach ($foldersToObserveCommitsIn as $folderNameToConsiderCommits) {
            $command .= sprintf(' --path %s', escapeshellarg($folderNameToConsiderCommits));
        }

        return $command;
    }

    protected function push(string $remote): void
    {
        echo sprintf('Pushing results to %s', $remote) . PHP_EOL;

        $remoteRefs = $this->getRemoteRefs($remote);

        // push branches that look like version numbers, and main, if they changed.
        // Branches map to dev versions on Packagist and are mutable by definition,
        // so force-pushing an updated branch is fine.
        $this->pushBranches($remote, 'refs/heads/[0-9]*.[0-9]*', $remoteRefs);
        $this->pushBranches($remote, 'refs/heads/main', $remoteRefs);

        // push tags: never overwrite an existing tag, they map to immutable
        // Packagist versions and their references must never change.
        $this->pushTags($remote, $remoteRefs);
    }

    /**
     * Returns the refs currently present on the remote, as a map of
     * fully qualified ref name => object hash.
     *
     * @param string $remote
     * @return array<string, string>
     */
    protected function getRemoteRefs(string $remote): array
    {
        [, $output] = $this->execute(sprintf('git ls-remote %s', escapeshellarg($remote)));

        $remoteRefs = [];
        foreach ($output as $line) {
            [$hash, $refname] = array_pad(explode("\t", trim($line), 2), 2, null);
            if ($hash !== null && $refname !== null) {
                $remoteRefs[$refname] = $hash;
            }
        }

        return $remoteRefs;
    }

    /**
     * Returns the local refs matching the given filter, as a map of
     * fully qualified ref name => object hash.
     *
     * @param string $refFilter
     * @return array<string, string>
     */
    protected function getLocalRefs(string $refFilter): array
    {
        [, $output] = $this->execute(sprintf(
            "git for-each-ref --format='%%(refname) %%(objectname)' %s",
            $refFilter
        ));

        $localRefs = [];
        foreach ($output as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (is_array($parts) && count($parts) === 2) {
                [$refname, $hash] = $parts;
                $localRefs[$refname] = $hash;
            }
        }

        return $localRefs;
    }

    /**
     * Push to given remote everything matching refFilter, but only if it
     * has a composer.json in its root and only refs that are new or changed
     * on the remote. Force-pushes branches, as they are mutable.
     *
     * @param string $remote
     * @param string $refFilter
     * @param array<string, string> $remoteRefs
     * @return void
     */
    protected function pushBranches(string $remote, string $refFilter, array $remoteRefs): void
    {
        $refsToPush = [];
        foreach ($this->getLocalRefs($refFilter) as $refname => $hash) {
            if (isset($remoteRefs[$refname]) && $remoteRefs[$refname] === $hash) {
                continue;
            }
            if (!$this->refHasComposerJson($refname)) {
                continue;
            }
            $refsToPush[] = $refname;
        }

        if ($refsToPush === []) {
            return;
        }

        $this->execute(sprintf(
            'git push -f %s %s',
            escapeshellarg($remote),
            implode(' ', array_map('escapeshellarg', $refsToPush))
        ));
    }

    /**
     * Push tags that are new on the remote. If a tag already exists remotely
     * and our recomputed hash for it differs, we abort: published Packagist
     * versions are immutable, so existing tag references must never change.
     *
     * @param string $remote
     * @param array<string, string> $remoteRefs
     * @return void
     */
    protected function pushTags(string $remote, array $remoteRefs): void
    {
        $refsToPush = [];
        foreach ($this->getLocalRefs('refs/tags/*') as $refname => $hash) {
            if (!isset($remoteRefs[$refname])) {
                $refsToPush[] = $refname;
                continue;
            }
            if ($remoteRefs[$refname] === $hash) {
                continue;
            }
            echo sprintf(
                'ERROR: Refusing to push tag %s: remote is at %s but split produced %s. ' .
                'Published versions are immutable, fix the toolchain or tag a new version instead!' . PHP_EOL,
                $refname,
                $remoteRefs[$refname],
                $hash
            );
            exit(1);
        }

        if ($refsToPush === []) {
            return;
        }

        // no --force: a failed push here means a race or a hash change, and must be investigated
        $this->execute(sprintf(
            'git push %s %s',
            escapeshellarg($remote),
            implode(' ', array_map('escapeshellarg', $refsToPush))
        ));
    }

    /**
     * @param string $refname
     * @return bool
     */
    protected function refHasComposerJson(string $refname): bool
    {
        [, $output] = $this->execute(sprintf('git ls-tree %s composer.json', escapeshellarg($refname)), false);
        return $output !== [];
    }

    protected function execute(string $command, bool $exitOnError = true): array
    {
        $output = [];
        $exitCode = null;

        echo ' >> ' . $command . PHP_EOL;
        exec($command, $output, $exitCode);

        if ($exitOnError === true && $exitCode !== 0) {
            echo sprintf('Command "%s" had a problem, exit code %s', $command, $exitCode) . PHP_EOL;
            exit($exitCode);
        }

        return [$exitCode, $output];
    }

    protected function notifyPackagist(string $remote): void
    {
        $user = getenv('PACKAGIST_USER');
        $token = getenv('PACKAGIST_TOKEN');
        if (!$user || !$token) {
            return;
        }
        // git@github.com:org/repo.git -> https://github.com/org/repo
        $url = preg_replace('#^git@github\.com:#', 'https://github.com/', $remote);
        $url = preg_replace('#\.git$#', '', $url);

        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/json',
            'content' => json_encode(['repository' => ['url' => $url]]),
            'ignore_errors' => true,
            'timeout' => 10
        ]]);
        $result = @file_get_contents(
            'https://packagist.org/api/update-package?username=' . urlencode($user) . '&apiToken=' . urlencode($token),
            false,
            $context
        );
        if ($result !== false) {
            $headers = http_get_last_response_headers();
            echo sprintf('Packagist notified for %s. Status: %s' . PHP_EOL, $url, $headers[0] ?? 'unknown');
        } else {
            echo 'ERROR on Packagist notification for %s' . PHP_EOL;
        }
    }
}
