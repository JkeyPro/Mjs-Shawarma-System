export default function EmptyState({ symbol = '＋', title, description, action }) {
  return (
    <div className="empty-state">
      <div className="empty-symbol" aria-hidden="true">{symbol}</div>
      <h2>{title}</h2>
      <p className="muted">{description}</p>
      {action}
    </div>
  )
}
