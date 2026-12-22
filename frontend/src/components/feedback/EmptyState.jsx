import { PackageOpen } from 'lucide-react'

export default function EmptyState({ icon: Icon = PackageOpen, title, description, action }) {
  return (
    <div className="empty-state">
      <div className="empty-symbol" aria-hidden="true"><Icon size={26} strokeWidth={1.9} /></div>
      <h2>{title}</h2>
      <p className="muted">{description}</p>
      {action}
    </div>
  )
}
