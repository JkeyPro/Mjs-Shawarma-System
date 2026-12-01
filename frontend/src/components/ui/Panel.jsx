export default function Panel({
  children,
  className = '',
  padded = false,
  ...props
}) {
  const classes = ['panel', padded && 'panel-pad', className]
    .filter(Boolean)
    .join(' ')

  return (
    <section className={classes} {...props}>
      {children}
    </section>
  )
}
