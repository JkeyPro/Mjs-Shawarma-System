import { createBrowserRouter, Navigate } from 'react-router-dom'
import {
  CustomerPage,
  EmployeePage,
  NotFoundPage,
  WorkspaceRouteLayout,
} from './App.jsx'
import { customerRoutes, employeeRoutes } from './paths.js'

const customerRouteDefinitions = Object.entries(customerRoutes).map(([page, path]) => ({
  ...(path === '/' ? { index: true } : { path: path.slice(1) }),
  element: <CustomerPage page={page} />,
}))

const employeeRouteDefinitions = Object.entries(employeeRoutes).flatMap(([workspace, routes]) =>
  Object.entries(routes).map(([page, path]) => ({
    path: path.slice(1),
    element: <EmployeePage workspace={workspace} page={page} />,
  })),
)

export const router = createBrowserRouter([
  {
    path: '/',
    element: <WorkspaceRouteLayout />,
    children: [
      ...customerRouteDefinitions,
      { path: 'menu/:productId', element: <CustomerPage page="product" /> },
      { path: 'cashier', element: <Navigate to="cashier/dashboard" replace /> },
      { path: 'manager', element: <Navigate to="manager/overview" replace /> },
      { path: 'kitchen', element: <Navigate to="kitchen/orders" replace /> },
      ...employeeRouteDefinitions,
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
