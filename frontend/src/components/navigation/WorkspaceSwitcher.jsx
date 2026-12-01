export default function WorkspaceSwitcher({
  activeWorkspace,
  onSelect,
  workspaces,
  className = '',
}) {
  return (
    <div className={`workspace-switcher ${className}`} aria-label="Workspace preview">
      {Object.entries(workspaces).map(([workspace, label]) => (
        <button
          key={workspace}
          type="button"
          className={`button ghost small ${activeWorkspace === workspace ? 'active' : ''}`}
          aria-pressed={activeWorkspace === workspace}
          onClick={() => onSelect(workspace)}
        >
          {label}
        </button>
      ))}
    </div>
  )
}
