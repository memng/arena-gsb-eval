const typeOrders = [
  ['procurement', '采购任务'],
  ['nameplate', '铭牌制作'],
  ['acceptance', '机器验收', '验收任务'],
  ['packaging', '机器打包和贴唛头', '打包唛头'],
  ['shipment', '发货', '装柜发货'],
  ['fee', '费用模块'],
  ['document', '文件上传']
]

const normalize = (value) => String(value || '').trim().toLowerCase()

const rankMap = new Map()
typeOrders.forEach((keys, index) => {
  keys.forEach((key) => {
    rankMap.set(normalize(key), index)
  })
})

export const taskTypeRank = (task = {}) => {
  const candidates = [
    normalize(task.type),
    normalize(task.type_label || task.label)
  ]
  for (const key of candidates) {
    if (key && rankMap.has(key)) {
      return rankMap.get(key)
    }
  }
  return candidates.find(Boolean) ? rankMap.size + 1 : rankMap.size + 2
}

export const sortTasksByType = (tasks = []) => {
  const list = [...tasks]
  list.sort((a, b) => {
    const rankA = taskTypeRank(a)
    const rankB = taskTypeRank(b)
    if (rankA !== rankB) return rankA - rankB
    const dueA = a.due_at || a.deadline || ''
    const dueB = b.due_at || b.deadline || ''
    if (dueA && dueB && dueA !== dueB) return dueA.localeCompare(dueB)
    return Number(a.id || 0) - Number(b.id || 0)
  })
  return list
}

export const sortGroupedTaskSummaries = (groups = []) => {
  const list = [...groups]
  list.sort((a, b) => {
    const rankA = taskTypeRank(a)
    const rankB = taskTypeRank(b)
    if (rankA !== rankB) return rankA - rankB
    return (b.count || 0) - (a.count || 0)
  })
  return list
}
