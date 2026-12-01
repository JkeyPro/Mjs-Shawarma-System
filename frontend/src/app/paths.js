export const customerRoutes = {
  home: '/',
  menu: '/menu',
  cart: '/cart',
  tracking: '/tracking',
  account: '/account',
  checkout: '/checkout',
  login: '/login',
  register: '/register',
}

export const employeeRoutes = {
  cashier: {
    dashboard: '/cashier/dashboard',
    pos: '/cashier/pos',
    orders: '/cashier/orders',
    payment: '/cashier/payment',
    receipt: '/cashier/receipt',
    'cashier-account': '/cashier/account',
  },
  manager: {
    overview: '/manager/overview',
    orders: '/manager/orders',
    refunds: '/manager/refunds',
    promotions: '/manager/promotions',
    locations: '/manager/locations',
    deployments: '/manager/deployments',
    inventory: '/manager/inventory',
    staff: '/manager/staff',
    zones: '/manager/zones',
    settings: '/manager/settings',
    transfers: '/manager/transfers',
    reconciliation: '/manager/reconciliation',
    analytics: '/manager/analytics',
    activity: '/manager/activity',
    'manager-account': '/manager/account',
  },
  kitchen: {
    queue: '/kitchen/orders',
  },
}

export const workspaceRoutes = {
  storefront: customerRoutes.home,
  cashier: employeeRoutes.cashier.dashboard,
  manager: employeeRoutes.manager.overview,
  kitchen: employeeRoutes.kitchen.queue,
}

export function getRoutePath(routes, key) {
  const path = routes[key]

  if (!path) {
    throw new Error(`No route is configured for "${key}".`)
  }

  return path
}

export function getWorkspaceForPath(pathname) {
  const normalizedPath = pathname.replace(/\/+$/, '').toLowerCase() || '/'

  if (Object.values(customerRoutes).includes(normalizedPath)) {
    return 'storefront'
  }
  if (/^\/menu\/\d+$/.test(normalizedPath)) {
    return 'storefront'
  }

  for (const [workspace, routes] of Object.entries(employeeRoutes)) {
    if (normalizedPath === `/${workspace}` || Object.values(routes).includes(normalizedPath)) {
      return workspace
    }
  }

  return null
}
