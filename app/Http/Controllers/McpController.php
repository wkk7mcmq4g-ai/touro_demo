<?php

namespace App\Http\Controllers;

use App\Mcp\DatabaseTools;
use App\Mcp\Prompts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MCP server (Model Context Protocol, "Streamable HTTP", stateless): an AI assistant such as Claude
 * connects here to read the database with the tools in App\Mcp\DatabaseTools. JSON-RPC 2.0 over
 * POST; every answer is plain JSON (no event stream, no sessions). Off unless MCP_TOKEN is set; the
 * token comes as "Authorization: Bearer …" or in the address (/mcp/<token>, for apps that can only
 * take a URL). Each tool call is written to storage/logs/mcp-*.log (tool, query, rows — no data).
 */
class McpController
{
    /** Protocol versions this server speaks; the newest first. */
    public const GLOSSARY_URI = 'business://glossary';

    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __invoke(Request $request, ?string $token = null): JsonResponse|Response
    {
        $secret = (string) config('mcp.token');
        $given = (string) ($token ?? $request->bearerToken() ?? '');
        if ($secret === '') {
            abort(404);
        }
        if ($given === '' || ! hash_equals($secret, $given)) {
            return response()->json(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (! $request->isMethod('post')) {
            // No server-to-client event stream; the client falls back to plain POST answers.
            return response('', 405, ['Allow' => 'POST']);
        }

        $message = json_decode($request->getContent(), true);
        if (! is_array($message)) {
            return $this->error(null, -32700, 'Parse error');
        }
        if (array_is_list($message)) {
            return $this->error(null, -32600, 'Batches are not supported');
        }

        $id = $message['id'] ?? null;
        $method = (string) ($message['method'] ?? '');
        $params = (array) ($message['params'] ?? []);

        // Notifications (initialized, cancelled…) and responses need no answer.
        if (! array_key_exists('id', $message)) {
            return response('', 202);
        }

        return match ($method) {
            'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false], 'prompts' => ['listChanged' => false], 'resources' => ['listChanged' => false]],
                'serverInfo' => ['name' => str((string) config('business.name'))->slug()->append('-db')->toString(), 'title' => config('business.name').' database', 'version' => (string) config('app.version', '1.0')],
                'instructions' => 'Read-only access to the '.config('business.name').' transfers database (MariaDB). '
                    .'For common questions use the ready tools (day_briefing, kpis, unassigned, to_invoice, fleet_usage, customer_report, booking_pace, data_checks); '
                    .'for anything else read the glossary tool first, then list_tables / describe_table / run_sql. '
                    .'Leave out cancelled jobs unless asked. Customers\' names, phones and e-mails are hidden by design. '
                    .'Empty text is \'\' not NULL. Amounts are in euros. Refer to jobs by #id with their link. '
                    .'Draw a chart when showing a trend. Answer in the user\'s language. Today is '.now()->toDateString().'.',
            ]),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => DatabaseTools::definitions()]),
            'tools/call' => $this->call($request, $id, $params),
            'prompts/list' => $this->result($id, ['prompts' => Prompts::definitions()]),
            'prompts/get' => ($prompt = Prompts::get((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? [])))
                ? $this->result($id, $prompt)
                : $this->error($id, -32602, 'Unknown prompt'),
            'resources/list' => $this->result($id, ['resources' => [[
                'uri' => self::GLOSSARY_URI, 'name' => 'glossary', 'title' => config('business.name').': how the data works',
                'description' => 'Job types, statuses, money columns, own vehicles vs partners, which tables hold what.', 'mimeType' => 'text/markdown',
            ]]]),
            'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
            'resources/read' => ($params['uri'] ?? '') === self::GLOSSARY_URI
                ? $this->result($id, ['contents' => [['uri' => self::GLOSSARY_URI, 'mimeType' => 'text/markdown', 'text' => DatabaseTools::glossary()]]])
                : $this->error($id, -32002, 'Resource not found'),
            default => $this->error($id, -32601, 'Method not found: '.$method),
        };
    }

    private function call(Request $request, mixed $id, array $params): JsonResponse
    {
        $name = (string) ($params['name'] ?? '');
        if (! in_array($name, array_column(DatabaseTools::definitions(), 'name'), true)) {
            return $this->error($id, -32602, 'Unknown tool: '.$name);
        }
        $arguments = (array) ($params['arguments'] ?? []);

        try {
            $answer = DatabaseTools::call($name, $arguments);
        } catch (Throwable $e) {
            report($e);
            $answer = ['ok' => false, 'error' => 'The database could not answer. Try again.'];
        }

        try {
            Log::build(['driver' => 'daily', 'path' => storage_path('logs/mcp.log'), 'days' => 30])->info($name, array_filter([
                'ip' => $request->ip(),
                'sql' => $arguments['sql'] ?? null,
                'table' => $arguments['table'] ?? null,
                'args' => array_diff_key($arguments, ['sql' => 1, 'table' => 1]) ?: null,
                'ok' => $answer['ok'],
                'rows' => $answer['data']['row_count'] ?? null,
                'error' => $answer['error'] ?? null,
            ], fn ($v) => $v !== null));
        } catch (Throwable) {
        }

        $payload = $answer['ok'] ? $answer['data'] : ['error' => $answer['error']];

        return $this->result($id, array_filter([
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $answer['ok'] ? $payload : null,
            'isError' => $answer['ok'] ? null : true,
        ], fn ($v) => $v !== null));
    }

    private function result(mixed $id, mixed $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function error(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
