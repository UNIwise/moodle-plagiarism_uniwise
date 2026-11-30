<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Test helpers for faking Originality API responses.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_uniwise;

/**
 * Configures the plugin against a fake API and queues responses for Moodle's curl mock.
 */
trait api_mock_trait {
    /**
     * Enable the plugin with API settings and a cached access token, so no token request is made.
     */
    protected function configure_api(): void {
        set_config('originality_use', 1, 'plagiarism_uniwise');
        set_config('originality_api_url', 'https://api.example.com', 'plagiarism_uniwise');
        set_config('originality_client_id', 'testid', 'plagiarism_uniwise');
        set_config('originality_client_secret', 'testsecret', 'plagiarism_uniwise');

        $client = api_client::create();
        $method = new \ReflectionMethod($client, 'get_token_cache_key');
        $method->setAccessible(true);
        \cache::make('plagiarism_uniwise', 'accesstoken')->set(
            $method->invoke($client),
            ['token' => 'test-token', 'expiry' => time() + HOURSECS]
        );
        \plagiarism_plugin_uniwise::reset_request_cache();
    }

    /**
     * Queue API responses, returned in the given order by the next curl requests (always with HTTP 200).
     *
     * @param array<int, array<string, mixed>> $responses Response bodies, encoded as JSON.
     */
    protected function queue_api_responses(array $responses): void {
        // Moodle's curl mock pops responses from the end of its list.
        foreach (array_reverse($responses) as $response) {
            \curl::mock_response(json_encode($response, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Build an API document as returned by the search and get endpoints.
     *
     * @param string $id Document ID.
     * @param string $status API status (in_progress, available, complete or failed).
     * @param float|null $score Score from 0 to 1.
     * @return array<string, mixed>
     */
    protected function api_document(string $id, string $status, ?float $score = null): array {
        $result = $score === null ? [] : ['score' => $score, 'viewerLink' => 'https://viewer.example.com/?token=' . $id];
        return ['id' => (int) $id, 'status' => $status, 'result' => $result];
    }
}
