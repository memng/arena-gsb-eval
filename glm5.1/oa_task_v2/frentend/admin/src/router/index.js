import { createRouter, createWebHistory } from 'vue-router'
import Layout from '../views/Layout.vue'
import Dashboard from '../views/Dashboard.vue'
import Orders from '../views/Orders.vue'
import OrderDetail from '../views/OrderDetail.vue'
import OrderEdit from '../views/OrderEdit.vue'
import Tasks from '../views/Tasks.vue'
import OrderTaskSettings from '../views/OrderTaskSettings.vue'
import Announcements from '../views/Announcements.vue'
import Departments from '../views/Departments.vue'
import Currencies from '../views/Currencies.vue'
import Voltages from '../views/Voltages.vue'
import UserAudit from '../views/UserAudit.vue'
import Suppliers from '../views/Suppliers.vue'
import Reimburse from '../views/Reimburse.vue'
import Leave from '../views/Leave.vue'
import LeaveTypes from '../views/LeaveTypes.vue'
import AttendanceRules from '../views/AttendanceRules.vue'
import AttendanceWifi from '../views/AttendanceWifi.vue'
import AttendanceRecords from '../views/AttendanceRecords.vue'
import Login from '../views/Login.vue'
import { ADMIN_TOKEN_KEY } from '../api'
import Inventory from '../views/Inventory.vue'
import DepartmentMembers from '../views/DepartmentMembers.vue'
import SalesRankingNote from '../views/SalesRankingNote.vue'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', component: Login },
    {
      path: '/',
      component: Layout,
      children: [
        { path: '', redirect: '/dashboard' },
        { path: 'dashboard', component: Dashboard },
        { path: 'orders', component: Orders },
        { path: 'orders/:id', component: OrderDetail },
        { path: 'orders/:id/edit', component: OrderEdit },
        { path: 'tasks', component: Tasks },
        { path: 'order-settings/tasks', component: OrderTaskSettings },
        { path: 'order-settings/currencies', component: Currencies },
        { path: 'order-settings/voltages', component: Voltages },
        { path: 'order-settings/ranking-note', component: SalesRankingNote },
        { path: 'announcements', component: Announcements },
        { path: 'departments', component: Departments },
        { path: 'department-members', component: DepartmentMembers },
        { path: 'attendance/rules', component: AttendanceRules },
        { path: 'attendance/records', component: AttendanceRecords },
        { path: 'attendance/wifi', component: AttendanceWifi },
        { path: 'suppliers', component: Suppliers },
        { path: 'inventory', component: Inventory },
        { path: 'reimburse', component: Reimburse },
        { path: 'leave/types', component: LeaveTypes },
        { path: 'leave', component: Leave },
        { path: 'users', component: UserAudit }
      ]
    }
  ]
})

router.beforeEach((to, from, next) => {
  const token = localStorage.getItem(ADMIN_TOKEN_KEY)
  if (to.path === '/login') {
    if (token) {
      next('/dashboard')
      return
    }
    next()
    return
  }
  if (!token) {
    next('/login')
    return
  }
  next()
})

export default router
