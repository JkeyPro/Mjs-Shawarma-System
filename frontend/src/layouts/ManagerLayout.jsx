import EmployeeLayout from './EmployeeLayout.jsx'

export default function ManagerLayout(props) {
  return <EmployeeLayout {...props} workspace="manager" />
}
