import { useState } from 'react'
import { Check, Save } from 'lucide-react'

export type Config = Record<string, string>
export type Project = {
  id: number
  name: string
  path: string
  config: Config
  plugins: Record<string, string>
}

const groups = {
  Application: [
    ['label', 'Display name'],
    ['appId', 'Application ID', 'org.example.app'],
    ['version', 'Version', '1.0.0'],
    ['code', 'Build number'],
    ['icon', 'Android icon', 'Absolute path to a square PNG'],
    ['host', 'Surface Go host', '127.0.0.1 for USB or your LAN IP'],
  ],
  Environment: [
    ['development', 'Development variables'],
    ['production', 'Production variables'],
  ],
  Android: [
    ['keystore', 'Keystore path', '/path/to/upload.jks'],
    ['alias', 'Key alias'],
    ['playKey', 'Google Play service account', '/path/to/google-play.json'],
  ],
  Apple: [
    ['identity', 'Keychain signing identity', 'Apple Distribution: …'],
    ['provision', 'Provisioning profile', '/path/to/app.mobileprovision'],
    ['entitlements', 'Entitlements', '/path/to/app.entitlements'],
    ['appleKey', 'App Store Connect API key', 'Fastlane API key JSON path'],
  ],
  Updates: [
    ['runtime', 'Native runtime version'],
    ['assets', 'Asset directory', 'Relative to project root'],
  ],
  GitHub: [
    ['repository', 'Repository', 'owner/repository'],
    ['branch', 'Branch', 'main'],
  ],
}
const hints = {
  Application:
    'Changes apply to new tasks. Only use a private LAN address on a trusted network.',
  Environment:
    'One APP_ or PUBLIC_ variable per line, e.g. PUBLIC_API_URL=https://example.com. Stored locally as plain text. Never enter secrets.',
  Android:
    'Production signing uses STUDIO_STORE_PASS and optionally STUDIO_KEY_PASS from the process environment. Set BUNDLETOOL_JAR for AAB builds.',
  Apple:
    'IPA builds require macOS, Xcode, an iOS PHP toolchain and SURFACE_SOURCE_ROOT. Credentials stay on the Mac.',
  Updates:
    'Only CSS, images and WOFF2 fonts are included. Change the runtime when native compatibility changes.',
  GitHub:
    'Builds uses surface-build.yml from the pushed branch. Automation uses surface.yml. Sign in with gh auth login first.',
}

export function ProjectSettings({
  project,
  save,
  busy,
}: {
  project: Project
  save: (config: Config) => Promise<boolean>
  busy: boolean
}) {
  const [section, setSection] = useState<keyof typeof groups>('Application')
  const [draft, setDraft] = useState(project.config)
  const [saved, setSaved] = useState(false)
  function change(key: string, value: string) {
    setSaved(false)
    setDraft((prev) => ({ ...prev, [key]: value }))
  }
  return (
    <form
      className="panel info settings"
      onSubmit={async (e) => {
        e.preventDefault()
        setSaved(await save(draft))
      }}
    >
      <div className="section-tabs">
        {(Object.keys(groups) as Array<keyof typeof groups>).map((name) => (
          <button
            key={name}
            type="button"
            className="tab"
            aria-pressed={section === name}
            onClick={() => setSection(name)}
          >
            {name}
          </button>
        ))}
      </div>
      <small>{hints[section]}</small>
      <div className="fields">
        {section === 'Application' && (
          <label>
            Build profile
            <select
              value={draft.mode}
              onChange={(e) => change('mode', e.target.value)}
            >
              <option value="development">Development</option>
              <option value="production">Production</option>
            </select>
          </label>
        )}
        {section === 'Updates' && (
          <label>
            Channel
            <select
              value={draft.channel}
              onChange={(e) => change('channel', e.target.value)}
            >
              <option value="staging">Staging</option>
              <option value="production">Production</option>
            </select>
          </label>
        )}
        {groups[section].map(([key, label, placeholder]) => (
          <label key={key}>
            {label}
            {section === 'Environment' ? (
              <textarea
                rows={7}
                placeholder="PUBLIC_API_URL=https://example.com"
                value={draft[key]}
                onChange={(e) => change(key, e.target.value)}
              />
            ) : (
              <input
                value={draft[key]}
                placeholder={placeholder}
                required={[
                  'label',
                  'appId',
                  'code',
                  'version',
                  'runtime',
                  'assets',
                  'branch',
                  'host',
                ].includes(key)}
                type={key === 'code' ? 'number' : 'text'}
                min={1}
                max={2100000000}
                pattern={
                  key === 'version' ? String.raw`\d+\.\d+\.\d+` : undefined
                }
                onChange={(e) => change(key, e.target.value)}
              />
            )}
          </label>
        ))}
      </div>
      <footer>
        <button disabled={busy} className="button primary">
          {saved ? <Check /> : <Save />}
          {saved ? 'Saved' : 'Save changes'}
        </button>
      </footer>
    </form>
  )
}
