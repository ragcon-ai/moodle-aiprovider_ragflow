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

namespace aiprovider_ragflow;

use core_ai\aiactions\generate_text;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Unit tests for the model (llm_id) a text action sends to RAGflow.
 *
 * @package    aiprovider_ragflow
 * @copyright  2026 RAGcon GmbH <info@ragcon.ai>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(abstract_processor::class)]
#[CoversClass(process_generate_text::class)]
final class process_generate_text_test extends \advanced_testcase {
    /**
     * Run a generate_text action against a mocked RAGflow and return [result, request history].
     *
     * @param Response[] $responses Mocked responses, in call order (assistant lookup, then completion).
     * @param string $storedmodel The llm_id stored in the action settings.
     * @return array
     */
    private function run_action(array $responses, string $storedmodel): array {
        $this->resetAfterTest();
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        foreach ($responses as $response) {
            $mock->append($response);
        }
        $provider = \core\di::get(\core_ai\manager::class)->create_provider_instance(
            classname: '\aiprovider_ragflow\provider',
            name: 'dummy',
            enabled: true,
            config: ['apikey' => 'key', 'baseurl' => 'https://ragflow.example.com'],
            actionconfig: [
                generate_text::class => [
                    'enabled' => true,
                    'settings' => ['chatid' => 'chat1', 'model' => $storedmodel],
                ],
            ],
        );
        $action = new generate_text(contextid: 1, userid: 1, prompttext: 'Hello');
        $result = (new process_generate_text($provider, $action))->process();
        return [$result, $history];
    }

    /**
     * Build the assistant-lookup response.
     *
     * @param string $llmid
     * @return Response
     */
    private static function chat_response(string $llmid): Response {
        return new Response(200, [], json_encode([
            'code' => 0,
            'data' => ['chats' => [['id' => 'chat1', 'llm_id' => $llmid]], 'total' => 1],
        ]));
    }

    /**
     * Build a successful completion response (without a model, so the sent one is reported).
     *
     * @return Response
     */
    private static function completion_response(): Response {
        return new Response(200, [], json_encode([
            'id' => 'c1',
            'choices' => [['message' => ['content' => 'Hi'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]));
    }

    /**
     * The model sent is the assistant's current llm_id, not the (possibly outdated) stored one.
     */
    public function test_model_is_read_live_from_assistant(): void {
        [$result, $history] = $this->run_action(
            [self::chat_response(' current '), self::completion_response()],
            'outdated'
        );
        $this->assertTrue($result->get_success());
        $this->assertCount(2, $history, 'one lookup and one completion - the lookup is not repeated');
        $sent = json_decode((string) $history[1]['request']->getBody());
        $this->assertSame('current', $sent->model);
        $this->assertSame('current', $result->get_model_used());
    }

    /**
     * A missing model is reported clearly, without RAGflow's raw message.
     */
    public function test_missing_model_is_reported_clearly(): void {
        [$result] = $this->run_action([
            self::chat_response('gone'),
            new Response(200, [], json_encode(['code' => 101, 'message' => "llm_id gone doesn't exist"])),
        ], 'gone');
        $this->assertFalse($result->get_success());
        $this->assertSame(get_string('error:modelmissing', 'aiprovider_ragflow'), $result->get_errormessage());
    }

    /**
     * When the assistant lookup yields nothing, the stored model is used as fallback.
     */
    public function test_model_falls_back_to_stored(): void {
        [$result, $history] = $this->run_action(
            [new Response(503), self::completion_response()],
            ' stored '
        );
        $this->assertTrue($result->get_success());
        $sent = json_decode((string) $history[1]['request']->getBody());
        $this->assertSame('stored', $sent->model);
    }
}
