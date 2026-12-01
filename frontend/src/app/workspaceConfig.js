export const cashierNavigation = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'pos', label: 'Point of sale' },
  { id: 'orders', label: 'Order management' },
  { id: 'payment', label: 'Payment' },
  { id: 'receipt', label: 'Receipt' },
  { id: 'cashier-account', label: 'Account' },
]

export const managerNavigation = [
  { id: 'overview', label: 'Overview' },
  { id: 'orders', label: 'Orders & delivery' },
  { id: 'refunds', label: 'Refunds' },
  { id: 'promotions', label: 'Promotions' },
  { id: 'locations', label: 'Locations' },
  { id: 'deployments', label: 'Cart deployments' },
  { id: 'inventory', label: 'Inventory' },
  { id: 'staff', label: 'Staff' },
  { id: 'zones', label: 'Delivery zones' },
  { id: 'analytics', label: 'Reports' },
  { id: 'settings', label: 'Settings' },
]

export const kitchenNavigation = [
  { id: 'queue', label: 'Preparation queue' },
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
  kitchen: {
    navigation: kitchenNavigation,
    heading: 'KITCHEN WORKSPACE',
  },
}

export const workspaceNames = {
  storefront: 'Customer site',
  cashier: 'Cashier',
  manager: 'Manager',
  kitchen: 'Kitchen Staff',
}

export const pageDescriptions = {
  dashboard: 'Cashier workspace overview',
  pos: 'Build a point-of-sale order',
  orders: 'Manage the order and delivery queue',
  payment: 'Review and record payment',
  receipt: 'Completed-order receipts',
  'cashier-account': 'Cashier account settings',
  overview: 'Business operations overview',
  refunds: 'Review GCash refund requests and record refund outcomes',
  promotions: 'Create and manage online promotions',
  locations: 'Manage permanent branches and event locations',
  deployments: 'Manage mobile-cart deployment records',
  inventory: 'Inventory accounts and stock balances',
  staff: 'Manage staff accounts and location assignments',
  zones: 'Manage delivery coverage and fees',
  analytics: 'Review operational reports and export date-filtered results',
  settings: 'Configure checkout and payment settings',
  queue: 'Orders assigned to your locations that are awaiting preparation',
}
