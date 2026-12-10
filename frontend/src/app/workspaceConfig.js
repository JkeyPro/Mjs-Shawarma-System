export const cashierNavigation = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'pos', label: 'Point of sale' },
  { id: 'orders', label: 'Order management' },
  { id: 'receipt', label: 'Receipt' },
  { id: 'cashier-account', label: 'Account' },
]

export const managerNavigation = [
  { id: 'overview', label: 'Overview' },
  { id: 'orders', label: 'Orders & delivery' },
  { id: 'refunds', label: 'Refunds' },
  { id: 'deployments', label: 'Cart deployments' },
  { id: 'inventory', label: 'Inventory' },
  { id: 'products', label: 'Products & recipes' },
  { id: 'staff', label: 'Staff' },
  { id: 'zones', label: 'Delivery zones' },
  { id: 'analytics', label: 'Reports' },
  { id: 'settings', label: 'Settings' },
]

export const employeeWorkspaceConfig = {
  cashier: {
    navigation: cashierNavigation,
    heading: 'CASHIER WORKSPACE',
  },
  manager: {
    navigation: managerNavigation,
    heading: 'MANAGEMENT WORKSPACE',
  },
}

export const workspaceNames = {
  storefront: 'Customer site',
  cashier: 'Cashier',
  manager: 'Manager',
}

export const pageDescriptions = {
  dashboard: 'Cashier workspace overview',
  pos: 'Build a point-of-sale order',
  orders: 'Manage the order and delivery queue',
  receipt: 'Completed-order receipts',
  'cashier-account': 'Cashier account settings',
  overview: 'Business operations overview',
  refunds: 'Review GCash refund requests and record refund outcomes',
  locations: 'Manage permanent branches and event locations',
  deployments: 'Manage mobile-cart deployment records',
  inventory: 'Inventory accounts and stock balances',
  products: 'Manage the customer menu, POS products, ingredients, and recipes',
  staff: 'Manage staff accounts and location assignments',
  zones: 'Manage delivery coverage and fees',
  analytics: 'Review operational reports and export date-filtered results',
  settings: 'Configure checkout and payment settings',
}
