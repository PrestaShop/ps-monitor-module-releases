<?php

namespace App\PrestaShopModulesReleaseMonitor;

use DateTime;
use Exception;
use Github\Client;

class BranchManager
{
    /**
     * @var Client
     */
    private $client;

    /**
     * @param Client $client
     */
    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * @param string $repositoryName
     * @return array|null Repository data
     *
     * Inspired by https://github.com/PrestaShop/presthubot ModuleChecker::findReleaseStatus()
     */
    public function getReleaseData($repositoryName)
    {
        // Try to get data about latest release of this module
        $latestRelease = null;
        try {
            $release = $this->client->api('repo')->releases()->latest(
                'prestashop',
                $repositoryName,
            );
            if (!empty($release)) {
                // Check if there is a proper zip attached
                $built_zip = false;
                foreach ($release['assets'] as $asset) {
                    // Accept both "<repo>.zip" and versioned names like "<repo>-v1.2.3.zip"
                    if (preg_match('/^' . preg_quote($repositoryName, '/') . '(-.*)?\.zip$/', $asset['name'])) {
                        $built_zip = true;
                    }
                }

                // Load info about the release
                $latestRelease = [
                    'date' => (new DateTime($release['created_at']))->format('Y-m-d H:i:s'),
                    'name' => $release['name'],
                    'tag' => $release['tag_name'],
                    'url' => $release['html_url'],
                    'date_published' => (new DateTime($release['published_at']))->format('Y-m-d H:i:s'),
                    'built_zip' => $built_zip,
                ];
            }
        } catch (Exception $e) {
        }

        // Milestone information
        $milestoneInformation = [
            'last' => [],
            'next' => [],
            'old' => [],
        ];

        // Get all milestones from this repository
        $milestones = $this->client->api('issue')->milestones()->all(
            'prestashop',
            $repositoryName,
            [
                'state' => 'all',
                'per_page' => 100,
            ]
        );

        // Try to fetch milestone for current release
        if (!empty($latestRelease)) {
            // Get milestone name to search for
            $milestoneVersion = preg_replace('/[^0-9.]/', '', $latestRelease['name']);
            foreach ($milestones as $milestone) {
                // Titles in the wild are inconsistent (leading spaces, etc.),
                // normalize before comparing to avoid mis-sorting.
                $title = trim($milestone['title']);

                // If we have a milestone with the same name as last release tag
                if ($title == $milestoneVersion) {
                    $milestoneInformation['last'][] = [
                        'title' => $title,
                        'state' => $milestone['state'],
                        'url' => $milestone['html_url'],
                    ];

                // Try to find next milestone higher than the last released version
                } elseif (version_compare($title, $milestoneVersion, '>') && $milestone['state'] == 'open') {
                    $milestoneInformation['next'][] = [
                        'title' => $title,
                        'state' => $milestone['state'],
                        'url' => $milestone['html_url'],
                    ];

                // We list some old milestones that are still open
                } elseif ($milestone['state'] == 'open') {
                    $milestoneInformation['old'][] = [
                        'title' => $title,
                        'state' => $milestone['state'],
                        'url' => $milestone['html_url'],
                    ];
                }
            }
        // If module was not released yet
        } else {
            foreach ($milestones as $milestone) {
                if ($milestone['state'] == 'open') {
                    $milestoneInformation['next'][] = [
                        'title' => trim($milestone['title']),
                        'state' => $milestone['state'],
                        'url' => $milestone['html_url'],
                    ];
                }
            }
        }

        // The next release is prepared on the default branch (dev for most modules)
        $repository = $this->client->api('repo')->show('prestashop', $repositoryName);
        $defaultBranch = $repository['default_branch'];

        // Commits since the last release: the default branch compared with the tag of the latest release.
        // Modules are released from a tag, they no longer keep a master branch in sync with the releases.
        $ahead = $behind = null;
        if (!empty($latestRelease)) {
            try {
                $comparison = $this->client->api('repo')->commits()->compare(
                    'prestashop',
                    $repositoryName,
                    $latestRelease['tag'],
                    $defaultBranch
                );
                $ahead = $comparison['ahead_by'];
                $behind = $comparison['behind_by'];
            } catch (Exception $e) {
            }
        }

        // Release pull requests target master (or main) on modules that still have this branch
        $releaseBranch = null;
        $references = $this->client->api('gitData')->references()->branches('prestashop', $repositoryName);
        foreach ($references as $branchData) {
            if ($branchData['ref'] === 'refs/heads/master') {
                $releaseBranch = 'master';
            }
            if ($branchData['ref'] === 'refs/heads/main' && $defaultBranch !== 'main') {
                $releaseBranch = 'main';
            }
        }

        // Get next release PR information
        $openPullRequests = [];
        if ($releaseBranch !== null) {
            $openPullRequests = $this->client->api('pull_request')->all('prestashop', $repositoryName, array('state' => 'open', 'base' => $releaseBranch));
        }
        if (!empty($openPullRequests)) {
            // QA assigned
            $assignee = isset($openPullRequests[0]['assignee']['login']) ? $openPullRequests[0]['assignee']['login'] : '';

            // Waiting for QA?
            $waitingForQa = false;
            foreach ($openPullRequests[0]['labels'] as $label) {
                if ($label['name'] == 'waiting for QA') {
                    $waitingForQa = true;
                }
            }

            $openPullRequest = [
                'link' => $openPullRequests[0]['html_url'],
                'number' => $openPullRequests[0]['number'],
                'title' => $openPullRequests[0]['title'],
                'assignee' => $assignee,
                'waitingForQa' => $waitingForQa,
            ];
        } else {
            $openPullRequest = false;
        }

        return [
            // null when the module has no release, or when its tag cannot be compared
            'behind' => $behind,
            'ahead' => $ahead,
            'latestRelease' => $latestRelease,
            'pullRequest' => $openPullRequest,
            'milestoneInformation' => $milestoneInformation,
            'moduleFileVersion' => $this->getModuleFileVersion($repositoryName, $defaultBranch),
            'configFileVersion' => $this->getConfigFileVersion($repositoryName, $defaultBranch),
        ];
    }

    public function getModuleFileVersion($repositoryName, $branch = 'dev')
    {
        $data = @file_get_contents('https://raw.githubusercontent.com/PrestaShop/' . $repositoryName . '/' . $branch . '/' . $repositoryName . '.php');
        if (empty($data)) {
            return null;
        }

        $data = explode('$this->version', $data)[1];
        $data = explode(';', $data)[0];
        $data = preg_replace('/[^0-9.]/', '', $data);
        if (empty($data)) {
            return null;
        }

        return $data;
    }

    public function getConfigFileVersion($repositoryName, $branch = 'dev')
    {
        $data = @file_get_contents('https://raw.githubusercontent.com/PrestaShop/' . $repositoryName . '/' . $branch . '/config.xml');
        if (empty($data)) {
            return null;
        }

        $data = explode('<version>', $data)[1];
        $data = explode('</version>', $data)[0];
        $data = preg_replace('/[^0-9.]/', '', $data);
        if (empty($data)) {
            return null;
        }

        return $data;
    }
}
