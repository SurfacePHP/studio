import { Check, Copy, Plug } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'

export type McpServer = {
  command: string
  args: string[]
  env: Record<string, string>
}

export function CopyButton({
  text,
  label,
  primary = false,
}: {
  text: string
  label: string
  primary?: boolean
}) {
  const [message, setMessage] = useState('')
  const timer = useRef<number | undefined>(undefined)
  useEffect(() => () => window.clearTimeout(timer.current), [])
  async function copy() {
    try {
      await navigator.clipboard.writeText(text)
      setMessage('Copied')
    } catch {
      setMessage('Copy failed')
    }
    window.clearTimeout(timer.current)
    timer.current = window.setTimeout(() => setMessage(''), 2200)
  }
  return (
    <span className="copy-control">
      <button
        type="button"
        disabled={!text}
        className={`button ${primary ? 'primary' : ''}`}
        onClick={copy}
      >
        {message === 'Copied' ? <Check aria-hidden /> : <Copy aria-hidden />}
        {label}
      </button>
      <span role="status">{message}</span>
    </span>
  )
}

const files = {
  'Claude Code': null,
  Codex: null,
  OpenCode: 'opencode.json',
  Cursor: '.cursor/mcp.json',
  'Claude Desktop': 'claude_desktop_config.json',
  'VS Code': '.vscode/mcp.json',
}

function installCommand(
  client: 'Claude Code' | 'Codex',
  server: McpServer,
  windows: boolean,
) {
  const quote = (value: string) =>
    `'${value.replaceAll("'", windows ? "''" : "'\\''")}'`
  const prefix =
    client === 'Codex'
      ? 'codex mcp add surface-studio'
      : 'claude mcp add --scope user surface-studio'
  return [
    prefix,
    ...Object.entries(server.env).map(
      ([key, value]) => `--env ${quote(`${key}=${value}`)}`,
    ),
    '--',
    quote(server.command),
    ...server.args.map(quote),
  ].join(' ')
}

export function McpPage({
  server,
  test,
  busy,
  windows,
}: {
  server: McpServer
  test: (builds: boolean) => Promise<string[]>
  busy: boolean
  windows: boolean
}) {
  const [client, setClient] = useState<keyof typeof files>('Claude Code')
  const [builds, setBuilds] = useState(false)
  const [tools, setTools] = useState<string[]>([])
  const { command, env } = server
  const args = builds ? [...server.args, '--allow-builds'] : server.args
  const config =
    client === 'OpenCode'
      ? {
          mcp: {
            'surface-studio': {
              type: 'local',
              command: [command, ...args],
              environment: env,
              enabled: true,
            },
          },
        }
      : client === 'VS Code'
        ? {
            servers: {
              'surface-studio': { type: 'stdio', command, args, env },
            },
          }
        : { mcpServers: { 'surface-studio': { command, args, env } } }
  const cli = client === 'Claude Code' || client === 'Codex'
  const snippet = cli
    ? installCommand(client, { command, args, env }, windows)
    : JSON.stringify(config, null, 2)
  return (
    <section className="panel info settings">
      <h2>Connect an agent</h2>
      <small>
        Run Surface Studio as a local MCP server over stdio. Your agent can list
        projects, inspect tasks and read logs. Logs may contain sensitive data.
      </small>
      <div className="section-tabs mt-6">
        {(Object.keys(files) as Array<keyof typeof files>).map((name) => (
          <button
            className="tab"
            key={name}
            disabled={busy}
            aria-pressed={client === name}
            onClick={() => setClient(name)}
          >
            {name}
          </button>
        ))}
      </div>
      <label>
        <input
          type="checkbox"
          checked={builds}
          disabled={busy}
          onChange={(e) => {
            setBuilds(e.target.checked)
            setTools([])
          }}
        />{' '}
        Allow checks and builds
      </label>
      {builds && (
        <p role="alert">
          Only use with trusted agents. Builds execute project code and can use
          your signing keys. Keep Studio running to process the queue.
        </p>
      )}
      <small>
        {cli ? (
          <>
            Run once in {windows ? 'PowerShell' : 'your terminal'} to add
            Surface Studio to your {client} user profile. Restart {client} after
            setup.
          </>
        ) : (
          <>
            Merge this into <code>{files[client]}</code> and restart the client.
            Preserve any existing servers.
          </>
        )}
      </small>
      <pre
        tabIndex={0}
        aria-label={cli ? 'MCP install command' : 'MCP configuration'}
      >
        {snippet}
      </pre>
      <footer>
        <CopyButton
          key={snippet}
          text={snippet}
          label={cli ? 'Copy command' : 'Copy config'}
          primary
        />
        <button
          className="button"
          disabled={busy}
          onClick={async () => {
            setTools([])
            setTools(await test(builds))
          }}
        >
          <Plug />
          Test server
        </button>
      </footer>
      <p role="status" className="mcp-result">
        {tools.length > 0 && (
          <>
            <Check />
            Local test passed · {tools.join(', ')}
          </>
        )}
      </p>
      <small>
        Try asking your agent: “Find the latest failed build in Surface Studio
        and explain the error.”
      </small>
    </section>
  )
}
