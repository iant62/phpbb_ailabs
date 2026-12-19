<?php

/**
 *
 * AI Labs extension
 *
 * @copyright (c) 2023, privet.fun, https://privet.fun
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace privet\ailabs\controller;

use privet\ailabs\includes\GenericCurl;
use Symfony\Component\HttpFoundation\JsonResponse;
use privet\ailabs\includes\AIController;
use privet\ailabs\includes\resultParse;

/*

config (example)

{
    "api_key": "<API_KEY>",
    "url_chat": "https://api.openai.com/v1/chat/completions",
    "model": "gpt-3.5-turbo",
    "temperature": 0.9,
    "max_tokens": 4096,
    "top_p": 1,
    "frequency_penalty": 0,
    "presence_penalty": 0.6,
    "prefix": "This is optional field you can remove it or populate with something like this -> Pretend your are Bender from Futurma",
    "prefix_tokens": 16
    "max_quote_length": 10
}

gpt-6-luna config (example)

{
    "api_key": "<API_KEY>",
    "url_chat": "https://api.openai.com/v1/chat/completions",
    "model": "gpt-6-luna",
    "max_tokens": 32768,
    "reasoning_effort": "medium",
    "max_quote_length": 10,
    "prefix": "",
    "prefix_tokens": 0
}

gpt-6.2-sol Responses API config (example)

{
    "api_key": "<API_KEY>",
    "url_chat": "https://api.openai.com/v1/responses",
    "model": "gpt-6.2-sol",
    "max_tokens": 32768,
    "reasoning_effort": "high",
    "web_search": true,
    "timeout": 180,
    "max_quote_length": 10,
    "prefix": "",
    "prefix_tokens": 0
}

template

{info}[quote={poster_name} post_id={post_id} user_id={poster_id}]{request}[/quote]{response}
{settings}

*/

class chatgpt extends AIController
{
    // https://platform.openai.com/docs/api-reference/chat/create#chat/create-max_tokens
    // By default, the number of tokens the model can return will be (4096 - prompt tokens).
    protected $max_tokens = 4096;
    protected $settings_override;

    protected function process()
    {
        $this->job['status'] = 'exec';

        $set = [
            'status'            => $this->job['status'],
            'log'               => json_encode($this->log)
        ];

        $this->job_update($set);
        $this->post_update($this->job);

        if (!empty($this->cfg->max_tokens)) {
            $this->max_tokens = (int)$this->cfg->max_tokens;
        }

        $prefix_tokens = empty($this->cfg->prefix_tokens) ? 0 : $this->cfg->prefix_tokens;

        $api_key = $this->cfg->api_key;
        $this->cfg->api_key = null;

        $api = new GenericCurl($api_key);
        $api->debug = $this->debug;
        $this->apply_api_timeout($api);

        $this->job['status'] = 'fail';
        $response = $this->language->lang('AILABS_ERROR_CHECK_LOGS');

        $api_response = null;

        $info = null;
        $content = [];
        $post_first_taken = null;
        $post_first_discarded = null;

        $history = $this->retrieve_history($this->max_tokens);
        $history_count = 0;
        $history_tokens = 0;

        $this->log['history'] = $history;
        $this->log_flush();

        if (!empty($history)) {
            foreach ($history as $key => $value) {

                if ($value['discard']) {
                    $post_first_discarded = $value['postid'];
                    break;
                }

                $history_count++;
                $post_first_taken = $value['postid'];
                $history_tokens += ($value['request_tokens'] + $value['response_tokens']);

                array_unshift(
                    $content,
                    ['role' => 'user', 'content' => $value['request']],
                    ['role' => 'assistant', 'content' => $value['response']]
                );
            }
        }

        $request_text = trim($this->job['request']);

        $request_text = trim($this->job['request']);

        $this->settings_override = '';
        $configuration = [];
        $reasoning_effort = $this->cfg_has_value('reasoning_effort')
            ? strtolower(trim((string) $this->cfg->reasoning_effort))
            : null;

        // Optional --reasoning_effort override for GPT-6 / configured reasoning models
        if ($reasoning_effort !== null || $this->is_gpt6_model()) {
            $effort_settings = [];
            $effort_info = '';
            if ($this->extract_settings($request_text, ['reasoning_effort' => 'reasoning_effort'], $effort_settings, $effort_info)) {
                if (!empty($effort_settings['reasoning_effort'])) {
                    $reasoning_effort = strtolower(trim((string) $effort_settings['reasoning_effort']));
                    $this->append_settings_override($effort_info);
                }
            }
        }

        $supports_sampling = $this->sampling_params_supported($reasoning_effort);
        $use_responses_api = $this->uses_responses_api();

        // Extract settings provided by user
        if ($supports_sampling) {
            if ($this->cfg_has_value('temperature')) {
                $configuration['temperature'] = (float) $this->cfg->temperature;
            }

            $temperature_info = '';
            if ($this->extract_numeric_settings($request_text, ['temperature' => 'temperature'], $configuration, $temperature_info)) {
                $this->append_settings_override($temperature_info);
            }
        }

        if (!empty($this->settings_override)) {
            $this->log['settings_override'] = $this->settings_override;
        }

        $content[] =  ['role' => 'user', 'content' => $request_text];

        if ($use_responses_api) {
            $request_json = $this->build_responses_request($content, $reasoning_effort, $supports_sampling, $configuration);
        } else {
            if (!empty($this->cfg->prefix))
                array_unshift(
                    $content,
                    ['role' => 'system', 'content' => $this->cfg->prefix]
                );

            $request_json = [
                'model'             => $this->cfg->model,
                'messages'          => $content,
            ];

            if ($supports_sampling) {
                if (isset($configuration['temperature'])) {
                    $request_json['temperature'] = (float) $configuration['temperature'];
                }
                if ($this->cfg_has_value('frequency_penalty')) {
                    $request_json['frequency_penalty'] = (float) $this->cfg->frequency_penalty;
                }
                if ($this->cfg_has_value('presence_penalty')) {
                    $request_json['presence_penalty'] = (float) $this->cfg->presence_penalty;
                }
            }

            if ($reasoning_effort !== null && $reasoning_effort !== '') {
                $request_json['reasoning_effort'] = $reasoning_effort;
            }
        }

        $this->log['request.json'] = $request_json;
        $this->log_flush();

        $request_tokens = 0;
        $response_tokens = 0;

        try {
            // https://api.openai.com/v1/chat/completions
            // https://api.openai.com/v1/responses
            $api_result = $api->sendRequest($this->cfg->url_chat, 'POST', $request_json);

            /*
                Chat Completions response example:
                {
                    'id': 'chatcmpl-1p2RTPYSDSRi0xRviKjjilqrWU5Vr',
                    'object': 'chat.completion',
                    'created': 1677649420,
                    'model': 'gpt-3.5-turbo',
                    'usage': {'prompt_tokens': 56, 'completion_tokens': 31, 'total_tokens': 87},
                    'choices': [
                        {
                            'message': {
                                'role': 'assistant',
                                'content': 'The 2020 World Series was played in Arlington, Texas at the Globe Life Field, which was the new home stadium for the Texas Rangers.'
                            },
                            'finish_reason': 'stop',
                            'index': 0
                        }
                    ]
                }
            */

            $json = json_decode($api_result);
            $this->log['response'] = $json;
            $this->log['response.codes'] = $api->responseCodes;

            $this->log_flush();

            if ($use_responses_api) {
                $extracted = $this->extract_responses_text($json);
                if ($this->responses_api_success($json, $api->responseCodes) && $extracted !== '') {
                    $this->job['status'] = 'ok';
                    $api_response = $extracted;
                    $response = $api_response;
                    $request_tokens = isset($json->usage->input_tokens) ? (int) $json->usage->input_tokens : 0;
                    $response_tokens = isset($json->usage->output_tokens) ? (int) $json->usage->output_tokens : 0;
                    if ($history_tokens > 0 || $prefix_tokens > 0) {
                        $this->log['request.tokens.raw'] = $request_tokens;
                        $request_tokens = $request_tokens - $history_tokens - $prefix_tokens;
                        $this->log['request.tokens.adjusted'] = $request_tokens;
                    }
                }
            } else if (
                empty($json->object) ||
                empty($json->choices) ||
                strpos($json->object, 'chat.completion') === false ||
                !in_array(200, $api->responseCodes)
            ) {
            } else {
                $this->job['status'] = 'ok';
                $api_response = $json->choices[0]->message->content;
                $response = $api_response;
                $request_tokens = $json->usage->prompt_tokens;
                $response_tokens = $json->usage->completion_tokens;
                if ($history_tokens > 0 || $prefix_tokens > 0) {
                    $this->log['request.tokens.raw'] = $request_tokens;
                    $request_tokens = $request_tokens - $history_tokens - $prefix_tokens;
                    $this->log['request.tokens.adjusted'] = $request_tokens;
                }
            }
        } catch (\Exception $e) {
            $this->log['exception'] = $e->getMessage();
            $this->log_flush();
        }

        $this->log['finish'] = date('Y-m-d H:i:s');

        if ($history_count > 0) {
            $viewtopic = "{$this->root_path}viewtopic.{$this->php_ext}";
            $discarded = '';
            if ($post_first_discarded != null) {
                $discarded = $this->language->lang('AILABS_POSTS_DISCARDED', $viewtopic, $post_first_discarded);
            }
            $total_posts_count = $history_count * 2 + 2;
            $total_tokens_used_count = $history_tokens + $request_tokens + $response_tokens;
            $info = $this->language->lang(
                'AILABS_DISCARDED_INFO',
                $viewtopic,
                $post_first_taken,
                $total_posts_count,
                $discarded,
                $total_tokens_used_count,
                $this->max_tokens
            );
        }

        $resultParse = new resultParse();
        $resultParse->message = $response;
        $resultParse->info = $info;
        $resultParse->settings = empty($this->settings_override) ? $this->settings_override : $this->language->lang('AILABS_SETTINGS_OVERRIDE', $this->settings_override);

        $response = $this->replace_vars($this->job, $resultParse);

        $data = $this->post_response($this->job, $response);

        $this->job['response_time'] = time();
        $this->job['response_post_id'] = $data['post_id'];

        $set = [
            'status'                        => $this->job['status'],
            'attempts'                      => $this->job['attempts'] + 1,
            'response_time'                 => $this->job['response_time'],
            'response'                      => utf8_encode_ucr($api_response),
            'request_tokens'                => $request_tokens,
            'response_post_id'              => $this->job['response_post_id'],
            'response_tokens'               => $response_tokens,
            'log'                           => json_encode($this->log)
        ];

        $this->job_update($set);
        $this->post_update($this->job);

        return new JsonResponse($this->log);
    }

    protected function cfg_has_value($name)
    {
        if (!is_object($this->cfg) || !property_exists($this->cfg, $name)) {
            return false;
        }

        $value = $this->cfg->$name;

        if ($value === null) {
            return false;
        }

        if (is_string($value) && trim($value) === '') {
            return false;
        }

        return true;
    }

    protected function model_name()
    {
        return $this->cfg_has_value('model') ? strtolower((string) $this->cfg->model) : '';
    }

    protected function is_gpt6_model()
    {
        return strpos($this->model_name(), 'gpt-6') !== false;
    }

    protected function is_gpt6_luna()
    {
        return strpos($this->model_name(), 'gpt-6-luna') !== false;
    }

    protected function is_gpt6_sol_or_astra()
    {
        $model = $this->model_name();
        return $this->is_gpt6_model() && (strpos($model, 'sol') !== false || strpos($model, 'astra') !== false);
    }

    /**
     * GPT-6 Luna and GPT-6 Sol/Astra models reject temperature.
     * Other GPT-6 models reject temperature unless reasoning_effort is explicitly none
     * (GPT-6 defaults to medium when reasoning_effort is omitted).
     */
    protected function sampling_params_supported($reasoning_effort)
    {
        if ($this->is_gpt6_luna() || $this->is_gpt6_sol_or_astra()) {
            return false;
        }

        if ($this->is_gpt6_model()) {
            return $reasoning_effort === 'none';
        }

        return true;
    }

    protected function append_settings_override($info)
    {
        $info = trim((string) $info);
        if ($info === '') {
            return;
        }

        $this->settings_override = trim($this->settings_override . ' ' . $info);
    }

    protected function uses_responses_api()
    {
        $url = $this->cfg_has_value('url_chat') ? (string) $this->cfg->url_chat : '';
        $path = parse_url($url, PHP_URL_PATH);
        if ($path === null || $path === false || $path === '') {
            $path = $url;
        }

        $path = rtrim((string) $path, '/');
        $suffix = '/responses';

        return strlen($path) >= strlen($suffix) && substr($path, -strlen($suffix)) === $suffix;
    }

    protected function apply_api_timeout(GenericCurl $api)
    {
        $timeout = 0;

        if ($this->cfg_has_value('timeout')) {
            $timeout = (int) $this->cfg->timeout;
        } else if ($this->uses_responses_api()) {
            $timeout = 180;
        }

        if ($timeout > 0) {
            $api->setTimeout($timeout);
        }
    }

    protected function build_responses_request($content, $reasoning_effort, $supports_sampling, $configuration)
    {
        $request_json = [
            'model' => $this->cfg->model,
            'input' => $content,
        ];

        if (!empty($this->cfg->prefix)) {
            $request_json['instructions'] = $this->cfg->prefix;
        }

        if ($reasoning_effort !== null && $reasoning_effort !== '') {
            $request_json['reasoning'] = ['effort' => $reasoning_effort];
        }

        $web_search_tool = $this->web_search_tool();
        if ($web_search_tool !== null) {
            $request_json['tools'] = [$web_search_tool];
        }

        if ($supports_sampling && isset($configuration['temperature'])) {
            $request_json['temperature'] = (float) $configuration['temperature'];
        }

        return $request_json;
    }

    protected function web_search_tool()
    {
        if (!is_object($this->cfg) || !property_exists($this->cfg, 'web_search') || empty($this->cfg->web_search)) {
            return null;
        }

        $tool = ['type' => 'web_search'];

        if (is_object($this->cfg->web_search) || is_array($this->cfg->web_search)) {
            $tool = array_merge($tool, (array) $this->cfg->web_search);
            $tool['type'] = 'web_search';
        }

        return $tool;
    }

    protected function responses_api_success($json, $response_codes)
    {
        return in_array(200, $response_codes) &&
            !empty($json) &&
            ((isset($json->object) && $json->object === 'response') || !empty($json->output)) &&
            (empty($json->status) || $json->status === 'completed');
    }

    protected function extract_responses_text($json)
    {
        if (!empty($json) && !empty($json->output_text) && is_string($json->output_text)) {
            return $json->output_text;
        }

        $chunks = [];

        if (empty($json) || empty($json->output) || !is_array($json->output)) {
            return '';
        }

        foreach ($json->output as $item) {
            if (empty($item) || !isset($item->type) || $item->type !== 'message') {
                continue;
            }

            if (isset($item->role) && $item->role !== 'assistant') {
                continue;
            }

            if (empty($item->content) || !is_array($item->content)) {
                continue;
            }

            foreach ($item->content as $part) {
                if (empty($part) || !isset($part->type)) {
                    continue;
                }

                if (($part->type === 'output_text' || $part->type === 'text') && !empty($part->text)) {
                    $chunks[] = $part->text;
                }
            }
        }

        return implode("\n", $chunks);
    }
}
