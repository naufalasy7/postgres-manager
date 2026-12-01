import React, { useEffect, useMemo, useRef, useState } from 'react'
import {
  Bot,
  Sparkles,
  Send,
  Square,
  Plus,
  Trash2,
  RefreshCw,
  Settings,
  Database,
  Play,
  Copy,
  Check,
  Download,
  Power,
  Cpu,
  MessageSquare,
  AlertCircle,
  CheckCircle2,
  Sliders,
  X,
  Loader2,
  Eye,
  Info,
  Table2,
  User as UserIcon,
  FolderKanban,
  FolderPlus,
  GitBranch,
  Globe,
  Link2,
  MoreHorizontal,
  Pencil
} from 'lucide-react'

interface Props {
  api: <T = any>(path: string, method?: string, body?: any) => Promise<T>
  xsrf: () => string
  apiBase: string
  currentUser?: {
    id: number
    name: string
    email: string
    role: string
    is_super_admin: boolean
  } | null
}

interface OllamaModel {
  name: string
  model?: string
  size?: number
  modified_at?: string
  details?: {
    family?: string
    parameter_size?: string
    quantization_level?: string
  }
  source?: string
}

interface OllamaStatus {
  online: boolean
  version?: string | null
  base_url: string
  is_local: boolean
  binary_installed: boolean
  binary_path?: string | null
  default_model: string
  models: OllamaModel[]
  running_models: any[]
  local_disk_models?: OllamaModel[]
  error?: string | null
}

interface WorkspaceItem {
  id: number
  name: string
  description?: string | null
  context_mode: 'global' | 'linked' | 'none'
  project_id?: number | null
  project_name?: string | null
  project_slug?: string | null
  project_repository?: string | null
  project_db_name?: string | null
  repository?: string | null
  model?: string | null
  system_prompt?: string | null
  conversations_count?: number
  updated_at?: string
}

interface ConversationItem {
  id: number
  workspace_id?: number | null
  workspace_name?: string | null
  title: string
  model: string
  project_id?: number | null
  project_name?: string | null
  repository?: string | null
  context_mode?: 'global' | 'linked' | 'auto' | 'none'
  system_prompt?: string | null
  settings?: {
    temperature?: number
    num_ctx?: number
    include_schema?: boolean
  }
  messages_count?: number
  updated_at?: string
}

interface ChatMessage {
  id: number | string
  role: 'user' | 'assistant' | 'system'
  content: string
  model?: string | null
  meta?: {
    tokens_per_sec?: number | null
    eval_count?: number
    total_duration_ms?: number
  } | null
  created_at?: string
}

interface SqlResult {
  columns: string[]
  rows: Record<string, any>[]
  row_count: number
  total_fetched: number
  truncated: boolean
  elapsed_ms: number
}

const RECOMMENDED_MODELS = [
  { name: 'qwen2.5:1.5b', label: 'Qwen 2.5 1.5B (~986 MB)', desc: 'Cepat, akurat untuk SQL & Bahasa Indonesia (ideal Raspberry Pi / CPU)' },
  { name: 'llama3.2:1b', label: 'Llama 3.2 1B (~1.3 GB)', desc: 'Ringan & cepat untuk chat umum' },
  { name: 'deepseek-r1:1.5b', label: 'DeepSeek R1 1.5B (~1.1 GB)', desc: 'Model reasoning ringkas' },
  { name: 'gemma2:2b', label: 'Gemma 2 2B (~1.6 GB)', desc: 'Kualitas teks baik untuk 2B parameter' },
  { name: 'qwen2.5-coder:1.5b', label: 'Qwen 2.5 Coder 1.5B (~986 MB)', desc: 'Khusus coding, SQL, & skrip' },
  { name: 'phi3:mini', label: 'Phi-3 Mini 3.8B (~2.2 GB)', desc: 'Penalaran lebih dalam (butuh RAM >= 4 GB)' }
]

const SYSTEM_PRESETS = [
  {
    id: 'pg_assistant',
    label: 'Asisten PostgreSQL & Repo',
    prompt:
      'Kamu adalah Asisten AI Lokal (Ollama) di dashboard Postgres Manager. Kamu terhubung dengan database PostgreSQL dan repository proyek. Jawab ringkas, jelas, dan berbahasa Indonesia. Jika membuat query PostgreSQL, bungkus dalam blok ```sql ... ``` dan gunakan nama tabel/kolom yang sesuai konteks.'
  },
  {
    id: 'devops_pi',
    label: 'DevOps & Raspberry Pi',
    prompt:
      'Kamu adalah asisten DevOps Linux, Nginx, PostgreSQL, dan Raspberry Pi. Berikan langkah teknis yang langsung bisa dijalankan, aman, dan hemat resource.'
  },
  {
    id: 'general',
    label: 'Asisten Umum',
    prompt: 'Kamu adalah asisten AI lokal yang membantu, jujur, dan ringkas dalam bahasa Indonesia.'
  }
]

const formatBytes = (bytes?: number | null) => {
  if (!bytes) return '-'
  if (bytes < 1048576) return (bytes / 1024).toFixed(0) + ' KB'
  if (bytes < 1073741824) return (bytes / 1048576).toFixed(0) + ' MB'
  return (bytes / 1073741824).toFixed(2) + ' GB'
}

const toSlug = (s: string) =>
  s
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 36)

const toPgIdent = (s: string) =>
  s
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .replace(/^[^a-z]/, 'p_$&')
    .slice(0, 36)

function parseMessageBlocks(content: string): Array<{ type: 'text' | 'code'; lang?: string; value: string }> {
  const blocks: Array<{ type: 'text' | 'code'; lang?: string; value: string }> = []
  const regex = /```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g
  let lastIndex = 0
  let match: RegExpExecArray | null

  while ((match = regex.exec(content)) !== null) {
    if (match.index > lastIndex) {
      blocks.push({ type: 'text', value: content.slice(lastIndex, match.index) })
    }
    blocks.push({
      type: 'code',
      lang: (match[1] || 'text').toLowerCase(),
      value: match[2].trimEnd()
    })
    lastIndex = regex.lastIndex
  }
  if (lastIndex < content.length) {
    blocks.push({ type: 'text', value: content.slice(lastIndex) })
  }
  return blocks
}

export default function LocalLlmChat({ api, xsrf, apiBase, currentUser }: Props) {
  const [status, setStatus] = useState<OllamaStatus | null>(null)
  const [statusLoading, setStatusLoading] = useState(true)
  const [startingDaemon, setStartingDaemon] = useState(false)

  const [projects, setProjects] = useState<any[]>([])
  const [repositories, setRepositories] = useState<any[]>([])
  const [templates, setTemplates] = useState<any[]>([])
  const [workspaces, setWorkspaces] = useState<WorkspaceItem[]>([])
  const [conversations, setConversations] = useState<ConversationItem[]>([])

  const [activeWorkspaceId, setActiveWorkspaceId] = useState<number | null>(null)
  const [activeConvId, setActiveConvId] = useState<number | null>(null)
  const [messages, setMessages] = useState<ChatMessage[]>([])

  // Chat context controls
  const [selectedModel, setSelectedModel] = useState('qwen2.5:1.5b')
  const [contextMode, setContextMode] = useState<'global' | 'linked' | 'none'>('global')
  const [selectedProjectId, setSelectedProjectId] = useState<string>('')
  const [selectedRepo, setSelectedRepo] = useState<string>('')
  const [includeSchema, setIncludeSchema] = useState(true)
  const [temperature, setTemperature] = useState(0.4)
  const [numCtx, setNumCtx] = useState(4096)
  const [systemPrompt, setSystemPrompt] = useState(SYSTEM_PRESETS[0].prompt)

  const [input, setInput] = useState('')
  const [streaming, setStreaming] = useState(false)
  const [errorMsg, setErrorMsg] = useState<string | null>(null)
  const [successMsg, setSuccessMsg] = useState<string | null>(null)
  const abortRef = useRef<AbortController | null>(null)
  const chatBottomRef = useRef<HTMLDivElement | null>(null)

  // Menus & Modals
  const [openMenuKey, setOpenMenuKey] = useState<string | null>(null)
  const [showModelsModal, setShowModelsModal] = useState(false)
  const [showSettingsModal, setShowSettingsModal] = useState(false)
  const [showContextModal, setShowContextModal] = useState(false)
  const [contextPreviewText, setContextPreviewText] = useState<string>('')
  const [contextLoading, setContextLoading] = useState(false)

  // New / Edit Project Modal (ChatGPT Project + Postgres Project Creator)
  const [showProjectModal, setShowProjectModal] = useState(false)
  const [projectModalTab, setProjectModalTab] = useState<'workspace' | 'new_db'>('workspace')
  const [editingWorkspace, setEditingWorkspace] = useState<WorkspaceItem | null>(null)
  const [wsForm, setWsForm] = useState({
    name: '',
    description: '',
    context_mode: 'global' as 'global' | 'linked' | 'none',
    project_id: '',
    repository: '',
    model: '',
    system_prompt: ''
  })
  const [newDbForm, setNewDbForm] = useState({
    name: '',
    slug: '',
    db_name: '',
    db_user: '',
    template_id: '',
    repository: '',
    backup_policy: 'none',
    description: ''
  })
  const [projectModalBusy, setProjectModalBusy] = useState(false)
  const [linkingBusy, setLinkingBusy] = useState(false)

  // Delete Project Modal (ChatGPT-style + optional DB project delete)
  const [deleteTargetWs, setDeleteTargetWs] = useState<WorkspaceItem | null>(null)
  const [alsoDeleteDbProject, setAlsoDeleteDbProject] = useState(false)
  const [deleteConfirmText, setDeleteConfirmText] = useState('')
  const [deletingProject, setDeletingProject] = useState(false)

  // Rename Chat Modal
  const [renameTargetConv, setRenameTargetConv] = useState<ConversationItem | null>(null)
  const [renameTitle, setRenameTitle] = useState('')

  // Settings form
  const [settingsUrl, setSettingsUrl] = useState('http://127.0.0.1:11434')
  const [settingsDefaultModel, setSettingsDefaultModel] = useState('qwen2.5:1.5b')
  const [savingSettings, setSavingSettings] = useState(false)

  // Pull Model state
  const [pullModelName, setPullModelName] = useState('')
  const [pullJob, setPullJob] = useState<{
    id: string
    model: string
    status: string
    percent: number
    message: string
    completed: boolean
    error?: string | null
  } | null>(null)
  const [modelDetails, setModelDetails] = useState<{ name: string; data: any } | null>(null)

  // SQL Execution per block key (with per-block target DB override in global mode)
  const [sqlResults, setSqlResults] = useState<Record<string, { loading?: boolean; error?: string; data?: SqlResult }>>({})
  const [sqlBlockProject, setSqlBlockProject] = useState<Record<string, string>>({})
  const [copiedKey, setCopiedKey] = useState<string | null>(null)

  const isOperator = currentUser?.role === 'user'
  const canManageOllama = !currentUser || currentUser.is_super_admin || currentUser.role === 'admin'
  const canManageProjects = !currentUser || !isOperator

  const loadStatus = async () => {
    setStatusLoading(true)
    try {
      const s = await api<OllamaStatus>('/llm/status')
      setStatus(s)
      setSettingsUrl(s.base_url || 'http://127.0.0.1:11434')
      setSettingsDefaultModel(s.default_model || 'qwen2.5:1.5b')
      setSelectedModel(prev => {
        const names = (s.models || []).map(m => m.name)
        if (prev && names.includes(prev)) return prev
        return s.default_model || names[0] || 'qwen2.5:1.5b'
      })
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal memuat status Ollama.')
    } finally {
      setStatusLoading(false)
    }
  }

  const loadAllMetadata = async () => {
    const [wsRes, convRes, projRes, repoRes, tplRes] = await Promise.allSettled([
      api<WorkspaceItem[]>('/llm/workspaces'),
      api<ConversationItem[]>('/llm/conversations'),
      api<any[]>('/projects'),
      api<any[]>('/repositories'),
      api<any[]>('/templates')
    ])
    if (wsRes.status === 'fulfilled') setWorkspaces(Array.isArray(wsRes.value) ? wsRes.value : [])
    if (convRes.status === 'fulfilled') setConversations(Array.isArray(convRes.value) ? convRes.value : [])
    if (projRes.status === 'fulfilled') setProjects(Array.isArray(projRes.value) ? projRes.value : [])
    if (repoRes.status === 'fulfilled') setRepositories(Array.isArray(repoRes.value) ? repoRes.value : [])
    if (tplRes.status === 'fulfilled' && Array.isArray(tplRes.value)) {
      setTemplates(tplRes.value)
      if (tplRes.value.length > 0) {
        setNewDbForm(prev => (prev.template_id ? prev : { ...prev, template_id: String(tplRes.value[0].id) }))
      }
    }
  }

  useEffect(() => {
    loadStatus()
    loadAllMetadata()
  }, [])

  useEffect(() => {
    chatBottomRef.current?.scrollIntoView({ behavior: 'smooth' })
  }, [messages, streaming])

  useEffect(() => {
    const closeMenu = () => setOpenMenuKey(null)
    window.addEventListener('click', closeMenu)
    return () => window.removeEventListener('click', closeMenu)
  }, [])

  // Poll pull job progress
  useEffect(() => {
    if (!pullJob || pullJob.completed) return
    const timer = setInterval(async () => {
      try {
        const next = await api(`/llm/models/pull/${pullJob.id}`)
        setPullJob(next)
        if (next.completed) {
          clearInterval(timer)
          loadStatus()
        }
      } catch {
        clearInterval(timer)
      }
    }, 1200)
    return () => clearInterval(timer)
  }, [pullJob?.id, pullJob?.completed])

  const selectedProject = useMemo(
    () => projects.find(p => String(p.id) === selectedProjectId) || null,
    [projects, selectedProjectId]
  )

  const activeWorkspace = useMemo(
    () => workspaces.find(w => w.id === activeWorkspaceId) || null,
    [workspaces, activeWorkspaceId]
  )

  const filteredConversations = useMemo(() => {
    if (!activeWorkspaceId) return conversations
    return conversations.filter(c => c.workspace_id === activeWorkspaceId)
  }, [conversations, activeWorkspaceId])

  const applyWorkspaceContext = (ws: WorkspaceItem | null) => {
    if (!ws) {
      setActiveWorkspaceId(null)
      setContextMode('global')
      setSelectedProjectId('')
      setSelectedRepo('')
      return
    }
    setActiveWorkspaceId(ws.id)
    setContextMode(ws.context_mode || (ws.project_id || ws.repository ? 'linked' : 'global'))
    setSelectedProjectId(ws.project_id ? String(ws.project_id) : '')
    setSelectedRepo(ws.repository || ws.project_repository || '')
    if (ws.model) setSelectedModel(ws.model)
    if (ws.system_prompt) setSystemPrompt(ws.system_prompt)
    else setSystemPrompt(SYSTEM_PRESETS[0].prompt)
  }

  const handleSelectWorkspace = (ws: WorkspaceItem | null) => {
    if (streaming) return
    applyWorkspaceContext(ws)
    setActiveConvId(null)
    setMessages([])
    setSqlResults({})
    setErrorMsg(null)
  }

  const openConversation = async (id: number) => {
    if (streaming) return
    setErrorMsg(null)
    try {
      const res = await api<{ conversation: ConversationItem; messages: ChatMessage[] }>(`/llm/conversations/${id}`)
      setActiveConvId(id)
      setMessages(res.messages || [])
      if (res.conversation.workspace_id) setActiveWorkspaceId(res.conversation.workspace_id)
      if (res.conversation.model) setSelectedModel(res.conversation.model)

      const cMode = res.conversation.context_mode
      if (cMode === 'global' || cMode === 'linked' || cMode === 'none') {
        setContextMode(cMode)
      } else {
        setContextMode(res.conversation.project_id || res.conversation.repository ? 'linked' : 'global')
      }

      setSelectedProjectId(res.conversation.project_id ? String(res.conversation.project_id) : '')
      setSelectedRepo(res.conversation.repository || '')
      if (res.conversation.system_prompt) setSystemPrompt(res.conversation.system_prompt)
      if (res.conversation.settings?.temperature !== undefined) setTemperature(res.conversation.settings.temperature)
      if (res.conversation.settings?.num_ctx !== undefined) setNumCtx(res.conversation.settings.num_ctx)
      if (res.conversation.settings?.include_schema !== undefined) setIncludeSchema(res.conversation.settings.include_schema)
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal membuka percakapan.')
    }
  }

  const handleNewChat = (forWorkspace?: WorkspaceItem | null) => {
    if (streaming) return
    if (forWorkspace !== undefined) {
      applyWorkspaceContext(forWorkspace)
    }
    setActiveConvId(null)
    setMessages([])
    setSqlResults({})
    setErrorMsg(null)
  }

  const handleDeleteConversation = async (id: number) => {
    try {
      await api(`/llm/conversations/${id}`, 'DELETE')
      setConversations(prev => prev.filter(c => c.id !== id))
      if (activeConvId === id) {
        setActiveConvId(null)
        setMessages([])
      }
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal menghapus percakapan.')
    }
  }

  const handleRenameConversation = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!renameTargetConv || !renameTitle.trim()) return
    try {
      const updated = await api<ConversationItem>(`/llm/conversations/${renameTargetConv.id}`, 'PATCH', {
        title: renameTitle.trim()
      })
      setConversations(prev => prev.map(c => (c.id === updated.id ? { ...c, title: updated.title } : c)))
      setRenameTargetConv(null)
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal mengganti nama chat.')
    }
  }

  // Open + New Project / Edit Project modal
  const openNewProjectModal = () => {
    setEditingWorkspace(null)
    setProjectModalTab('workspace')
    setWsForm({
      name: '',
      description: '',
      context_mode: 'global',
      project_id: '',
      repository: '',
      model: selectedModel || status?.default_model || 'qwen2.5:1.5b',
      system_prompt: ''
    })
    setNewDbForm({
      name: '',
      slug: '',
      db_name: '',
      db_user: '',
      template_id: templates[0]?.id ? String(templates[0].id) : '',
      repository: '',
      backup_policy: 'none',
      description: ''
    })
    setShowProjectModal(true)
  }

  const openEditWorkspaceModal = (ws: WorkspaceItem) => {
    setEditingWorkspace(ws)
    setProjectModalTab('workspace')
    setWsForm({
      name: ws.name,
      description: ws.description || '',
      context_mode: ws.context_mode || 'linked',
      project_id: ws.project_id ? String(ws.project_id) : '',
      repository: ws.repository || '',
      model: ws.model || selectedModel || 'qwen2.5:1.5b',
      system_prompt: ws.system_prompt || ''
    })
    setShowProjectModal(true)
  }

  const handleSaveWorkspace = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!wsForm.name.trim()) return
    setProjectModalBusy(true)
    setErrorMsg(null)
    try {
      const payload: any = {
        name: wsForm.name.trim(),
        description: wsForm.description.trim() || null,
        context_mode: wsForm.context_mode,
        project_id: wsForm.project_id ? Number(wsForm.project_id) : null,
        repository: wsForm.repository || null,
        model: wsForm.model || null,
        system_prompt: wsForm.system_prompt.trim() || null
      }
      if (editingWorkspace) {
        if (!wsForm.project_id) payload.clear_project = true
        if (!wsForm.repository) payload.clear_repository = true
        const updated = await api<WorkspaceItem>(`/llm/workspaces/${editingWorkspace.id}`, 'PATCH', payload)
        await loadAllMetadata()
        if (activeWorkspaceId === updated.id) applyWorkspaceContext(updated)
        setSuccessMsg(`Project "${updated.name}" berhasil diperbarui.`)
      } else {
        const created = await api<WorkspaceItem>('/llm/workspaces', 'POST', payload)
        await loadAllMetadata()
        handleSelectWorkspace(created)
        setSuccessMsg(`Project "${created.name}" siap digunakan.`)
      }
      setShowProjectModal(false)
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal menyimpan project workspace.')
    } finally {
      setProjectModalBusy(false)
    }
  }

  const handleCreateRealDbProject = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!newDbForm.name.trim() || !newDbForm.slug.trim() || !newDbForm.db_name.trim() || !newDbForm.db_user.trim()) return
    setProjectModalBusy(true)
    setErrorMsg(null)
    try {
      const createdProj = await api<any>('/projects', 'POST', {
        name: newDbForm.name.trim(),
        slug: newDbForm.slug.trim(),
        db_name: newDbForm.db_name.trim(),
        db_user: newDbForm.db_user.trim(),
        encoding: 'UTF8',
        locale: 'en_US.UTF-8',
        template_id: Number(newDbForm.template_id || templates[0]?.id || 1),
        backup_policy: newDbForm.backup_policy,
        repository: newDbForm.repository || null,
        description: newDbForm.description.trim() || null,
        auto_schema: Boolean(newDbForm.repository)
      })

      const projId = createdProj.project?.id || createdProj.id
      const createdWs = await api<WorkspaceItem>('/llm/workspaces', 'POST', {
        name: newDbForm.name.trim(),
        description: newDbForm.description.trim() || `DB: ${newDbForm.db_name}`,
        context_mode: 'linked',
        project_id: projId,
        repository: newDbForm.repository || null,
        model: selectedModel || status?.default_model || 'qwen2.5:1.5b'
      })

      await loadAllMetadata()
      handleSelectWorkspace(createdWs)
      setShowProjectModal(false)
      setSuccessMsg(
        `Project database "${newDbForm.name}" (${newDbForm.db_name}) berhasil dibuat & terhubung ke Ollama!` +
          (createdProj.password ? ` Password DB: ${createdProj.password}` : '')
      )
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal membuat project database baru.')
    } finally {
      setProjectModalBusy(false)
    }
  }

  const handleConfirmDeleteWorkspace = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!deleteTargetWs) return
    setDeletingProject(true)
    setErrorMsg(null)
    try {
      const q = alsoDeleteDbProject ? '?delete_db_project=1' : ''
      const res = await api<{ message?: string }>(`/llm/workspaces/${deleteTargetWs.id}${q}`, 'DELETE')
      if (activeWorkspaceId === deleteTargetWs.id) {
        setActiveWorkspaceId(null)
        setActiveConvId(null)
        setMessages([])
      }
      await loadAllMetadata()
      setDeleteTargetWs(null)
      setAlsoDeleteDbProject(false)
      setDeleteConfirmText('')
      if (res?.message) setSuccessMsg(res.message)
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal menghapus project.')
    } finally {
      setDeletingProject(false)
    }
  }

  const handleLinkRepoToProject = async () => {
    if (!selectedProjectId || !selectedRepo || !canManageProjects) return
    setLinkingBusy(true)
    setErrorMsg(null)
    try {
      const res = await api<{ message: string }>(`/projects/${selectedProjectId}/link-repo`, 'POST', {
        repository: selectedRepo
      })
      if (activeWorkspaceId) {
        await api(`/llm/workspaces/${activeWorkspaceId}`, 'PATCH', {
          project_id: Number(selectedProjectId),
          repository: selectedRepo,
          context_mode: 'linked'
        })
      }
      await loadAllMetadata()
      setSuccessMsg(res.message || `Repository "${selectedRepo}" berhasil dihubungkan ke proyek database.`)
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal menghubungkan repository ke proyek database.')
    } finally {
      setLinkingBusy(false)
    }
  }

  const handleStartOllama = async () => {
    setStartingDaemon(true)
    setErrorMsg(null)
    try {
      const res = await api<{ started: boolean; message: string; status: OllamaStatus }>('/llm/service/start', 'POST')
      if (res.status) setStatus(res.status)
      else await loadStatus()
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal menjalankan Ollama server.')
    } finally {
      setStartingDaemon(false)
    }
  }

  const handleSaveSettings = async (e: React.FormEvent) => {
    e.preventDefault()
    setSavingSettings(true)
    setErrorMsg(null)
    try {
      const updated = await api<OllamaStatus>('/llm/settings', 'PUT', {
        base_url: settingsUrl,
        default_model: settingsDefaultModel
      })
      setStatus(updated)
      setSelectedModel(updated.default_model)
      setShowSettingsModal(false)
    } catch (err: any) {
      setErrorMsg(err.message || 'Gagal menyimpan pengaturan Ollama.')
    } finally {
      setSavingSettings(false)
    }
  }

  const handlePullModel = async (modelToPull: string) => {
    const clean = modelToPull.trim()
    if (!clean) return
    setErrorMsg(null)
    try {
      const job = await api('/llm/models/pull', 'POST', { model: clean })
      setPullJob(job)
      setPullModelName('')
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal memulai unduhan model.')
    }
  }

  const handleDeleteModel = async (name: string) => {
    if (!window.confirm(`Hapus model "${name}" dari Ollama?`)) return
    try {
      await api('/llm/models', 'DELETE', { model: name })
      await loadStatus()
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal menghapus model.')
    }
  }

  const handleShowModel = async (name: string) => {
    try {
      const data = await api('/llm/models/show', 'POST', { model: name })
      setModelDetails({ name, data })
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal mengambil detail model.')
    }
  }

  const handleInspectContext = async () => {
    setShowContextModal(true)
    setContextLoading(true)
    setContextPreviewText('')
    try {
      const chunks: string[] = []
      if (contextMode === 'global' || (contextMode === 'linked' && !selectedProjectId && !selectedRepo)) {
        const g = await api<{ summary_text: string }>('/llm/global-context')
        chunks.push(g.summary_text)
      } else if (contextMode === 'linked') {
        if (selectedProjectId) {
          const p = await api<{ schema_text: string }>(`/llm/projects/${selectedProjectId}/schema`)
          chunks.push(p.schema_text)
        }
        if (selectedRepo) {
          const r = await api<{ repo_text: string }>(`/llm/repositories/${encodeURIComponent(selectedRepo)}/context`)
          chunks.push(r.repo_text)
        }
      } else {
        chunks.push('(Mode Umum — tidak ada konteks database maupun repository yang dikirim ke LLM.)')
      }
      setContextPreviewText(chunks.join('\n\n---\n\n'))
    } catch (e: any) {
      setContextPreviewText('Gagal memuat konteks: ' + (e.message || 'Error'))
    } finally {
      setContextLoading(false)
    }
  }

  const handleRunSql = async (blockKey: string, sql: string) => {
    const targetProjId = sqlBlockProject[blockKey] || selectedProjectId || (projects[0]?.id ? String(projects[0].id) : '')
    if (!targetProjId) {
      setSqlResults(prev => ({
        ...prev,
        [blockKey]: { error: 'Tidak ada proyek database yang dipilih untuk menjalankan query.' }
      }))
      return
    }
    setSqlResults(prev => ({ ...prev, [blockKey]: { loading: true } }))
    try {
      const data = await api<SqlResult>('/llm/execute-sql', 'POST', {
        project_id: Number(targetProjId),
        sql
      })
      setSqlResults(prev => ({ ...prev, [blockKey]: { data } }))
    } catch (e: any) {
      setSqlResults(prev => ({ ...prev, [blockKey]: { error: e.message || 'Gagal mengeksekusi SQL.' } }))
    }
  }

  const copyText = (key: string, text: string) => {
    navigator.clipboard?.writeText(text)
    setCopiedKey(key)
    setTimeout(() => setCopiedKey(k => (k === key ? null : k)), 1500)
  }

  const sendMessage = async (overrideText?: string) => {
    const promptText = (overrideText ?? input).trim()
    if (!promptText || streaming) return

    setErrorMsg(null)
    if (!overrideText) setInput('')

    const tempUserId = 'tmp-u-' + Date.now()
    const tempAssistantId = 'tmp-a-' + Date.now()

    setMessages(prev => [
      ...prev,
      { id: tempUserId, role: 'user', content: promptText, model: selectedModel },
      { id: tempAssistantId, role: 'assistant', content: '', model: selectedModel }
    ])
    setStreaming(true)

    const ctrl = new AbortController()
    abortRef.current = ctrl

    try {
      const targetUrl = (apiBase ? apiBase.replace(/\/$/, '') : '') + '/api/llm/chat'
      const effectiveMode =
        contextMode === 'linked' && !selectedProjectId && !selectedRepo ? 'global' : contextMode

      const res = await fetch(targetUrl, {
        method: 'POST',
        credentials: 'include',
        signal: ctrl.signal,
        headers: {
          Accept: 'text/event-stream',
          'Content-Type': 'application/json',
          'X-XSRF-TOKEN': xsrf()
        },
        body: JSON.stringify({
          conversation_id: activeConvId,
          workspace_id: activeWorkspaceId,
          message: promptText,
          model: selectedModel,
          project_id: effectiveMode === 'linked' && selectedProjectId ? Number(selectedProjectId) : null,
          repository: effectiveMode === 'linked' && selectedRepo ? selectedRepo : null,
          context_mode: effectiveMode,
          system_prompt: systemPrompt,
          temperature,
          num_ctx: numCtx,
          include_schema: includeSchema
        })
      })

      if (!res.ok) {
        const errBody = await res.json().catch(() => null)
        throw new Error(errBody?.message || `HTTP ${res.status} (${res.statusText})`)
      }
      if (!res.body) {
        throw new Error('Streaming tidak didukung oleh browser ini.')
      }

      const reader = res.body.getReader()
      const decoder = new TextDecoder()
      let buffer = ''
      let resolvedConvId = activeConvId

      while (true) {
        const { done, value } = await reader.read()
        if (done) break
        buffer += decoder.decode(value, { stream: true })

        const parts = buffer.split('\n\n')
        buffer = parts.pop() || ''

        for (const chunk of parts) {
          const line = chunk.split('\n').find(l => l.startsWith('data:'))
          if (!line) continue
          const jsonStr = line.slice(5).trim()
          if (!jsonStr) continue
          let ev: any
          try {
            ev = JSON.parse(jsonStr)
          } catch {
            continue
          }

          if (ev.type === 'start' && ev.conversation_id) {
            resolvedConvId = ev.conversation_id
            setActiveConvId(ev.conversation_id)
          } else if (ev.type === 'token' && ev.content) {
            setMessages(prev =>
              prev.map(m => (m.id === tempAssistantId ? { ...m, content: m.content + ev.content } : m))
            )
          } else if (ev.type === 'done') {
            setMessages(prev =>
              prev.map(m =>
                m.id === tempAssistantId
                  ? { ...m, id: ev.assistant_message_id || m.id, meta: ev.meta || null }
                  : m
              )
            )
          } else if (ev.type === 'error') {
            throw new Error(ev.error || 'Terjadi kesalahan saat inferensi Ollama.')
          }
        }
      }

      await loadAllMetadata()
      if (resolvedConvId && !activeConvId) {
        setActiveConvId(resolvedConvId)
      }
    } catch (err: any) {
      if (err?.name === 'AbortError') {
        setMessages(prev =>
          prev.map(m =>
            m.id === tempAssistantId && !m.content
              ? { ...m, content: '*(Generasi dihentikan oleh pengguna)*' }
              : m
          )
        )
      } else {
        setErrorMsg(err?.message || 'Gagal berkomunikasi dengan Local LLM.')
        setMessages(prev => prev.filter(m => !(m.id === tempAssistantId && m.content === '')))
      }
    } finally {
      setStreaming(false)
      abortRef.current = null
    }
  }

  const stopStreaming = () => {
    abortRef.current?.abort()
  }

  const quickPrompts = useMemo(() => {
    if (contextMode === 'linked' && selectedProject) {
      return [
        {
          title: 'Ringkasan Skema Tabel',
          prompt: `Jelaskan struktur tabel yang ada di database proyek "${selectedProject.name}" dan hubungannya.`
        },
        {
          title: 'Query Analitik Contoh',
          prompt: `Buatkan 3 query PostgreSQL SELECT untuk menganalisis data di database "${selectedProject.name}".`
        },
        {
          title: 'Saran Index & Optimasi',
          prompt: `Berdasarkan skema database "${selectedProject.name}", kolom apa saja yang sebaiknya diberi INDEX?`
        }
      ]
    }
    if (contextMode === 'linked' && selectedRepo) {
      return [
        {
          title: 'Analisis Struktur Repo',
          prompt: `Jelaskan arsitektur file dan skema database yang terdeteksi pada repository "${selectedRepo}".`
        },
        {
          title: 'Rekomendasi Skema PostgreSQL',
          prompt: `Buatkan query SQL atau evaluasi tabel PostgreSQL yang dibutuhkan oleh repository "${selectedRepo}".`
        },
        {
          title: 'Panduan Koneksi DB',
          prompt: `Bagaimana cara menghubungkan repository "${selectedRepo}" ke database PostgreSQL di Postgres Manager?`
        }
      ]
    }
    if (contextMode === 'global') {
      return [
        {
          title: 'Ringkasan Seluruh DB & Repo',
          prompt: 'Sebutkan seluruh proyek database dan repository yang ada saat ini beserta tabel-tabel utamanya.'
        },
        {
          title: 'Cek Repo Belum Linked',
          prompt: 'Repository mana saja yang belum terhubung ke database proyek, dan tabel apa yang terdeteksi di dalamnya?'
        },
        {
          title: 'Rekomendasi Arsitektur DB',
          prompt: 'Evaluasi daftar database proyek saat ini dan berikan saran optimasi atau keamanan PostgreSQL.'
        }
      ]
    }
    return [
      {
        title: 'Optimasi PostgreSQL di Pi',
        prompt: 'Berikan rekomendasi konfigurasi postgresql.conf untuk Raspberry Pi 4 agar stabil dan responsif.'
      },
      {
        title: 'Contoh Skema IoT JSONB',
        prompt: 'Buatkan contoh skema tabel PostgreSQL untuk menyimpan telemetri sensor IoT menggunakan JSONB dan index GIN.'
      },
      {
        title: 'Query CTE & Window Function',
        prompt: 'Jelaskan contoh penggunaan CTE (WITH) dan Window Function di PostgreSQL.'
      }
    ]
  }, [contextMode, selectedProject, selectedRepo])

  const availableModels = status?.models || []
  const needsRepoLinkAction =
    canManageProjects &&
    contextMode === 'linked' &&
    Boolean(selectedProjectId) &&
    Boolean(selectedRepo) &&
    selectedProject?.repository !== selectedRepo

  return (
    <div className="flex flex-col h-[calc(100vh-3rem)] gap-4">
      {/* Header & Status Bar */}
      <div className="rounded-xl border border-slate-800 bg-slate-900 p-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <div className="w-10 h-10 rounded-lg bg-emerald-500/15 border border-emerald-500/30 flex items-center justify-center">
            <Bot className="w-5 h-5 text-emerald-400" />
          </div>
          <div>
            <div className="flex items-center gap-2">
              <h2 className="text-base font-bold text-white">Ollama & Local LLM Chatbot</h2>
              {statusLoading ? (
                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] bg-slate-800 text-slate-300">
                  <Loader2 className="w-3 h-3 animate-spin" /> Memeriksa...
                </span>
              ) : status?.online ? (
                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                  <CheckCircle2 className="w-3 h-3" /> Ollama Online {status.version ? `v${status.version}` : ''}
                </span>
              ) : (
                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] bg-amber-500/15 text-amber-300 border border-amber-500/30">
                  <AlertCircle className="w-3 h-3" /> Ollama Offline
                </span>
              )}
            </div>
            <p className="text-xs text-slate-400">
              Terhubung ke Database & Repository • Endpoint:{' '}
              <span className="font-mono text-slate-300">{status?.base_url || 'http://127.0.0.1:11434'}</span>
              {status?.running_models && status.running_models.length > 0 && (
                <span className="ml-2 text-cyan-400">
                  • Aktif di RAM: {status.running_models.map((m: any) => m.name).join(', ')}
                </span>
              )}
            </p>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {!statusLoading && !status?.online && status?.is_local && canManageOllama && (
            <button
              onClick={handleStartOllama}
              disabled={startingDaemon}
              className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50"
            >
              {startingDaemon ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Power className="w-3.5 h-3.5" />}
              <span>{startingDaemon ? 'Menyalakan...' : 'Nyalakan Ollama'}</span>
            </button>
          )}
          <button
            onClick={() => {
              loadStatus()
              loadAllMetadata()
            }}
            title="Segarkan status Ollama, proyek DB, & repository"
            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-700 bg-slate-950 hover:bg-slate-800 px-3 py-1.5 text-xs text-slate-200"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${statusLoading ? 'animate-spin' : ''}`} />
            <span>Refresh</span>
          </button>
          <button
            onClick={() => setShowModelsModal(true)}
            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-700 bg-slate-950 hover:bg-slate-800 px-3 py-1.5 text-xs text-slate-200"
          >
            <Cpu className="w-3.5 h-3.5 text-cyan-400" />
            <span>Model ({availableModels.length})</span>
          </button>
          <button
            onClick={() => setShowSettingsModal(true)}
            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-700 bg-slate-950 hover:bg-slate-800 px-3 py-1.5 text-xs text-slate-200"
          >
            <Settings className="w-3.5 h-3.5 text-slate-300" />
            <span>Pengaturan</span>
          </button>
        </div>
      </div>

      {/* Main Layout: ChatGPT-style Sidebar (Projects + Chats) + Chat Area */}
      <div className="flex-1 min-h-0 grid grid-cols-1 lg:grid-cols-12 gap-4">
        {/* Left Sidebar */}
        <div className="lg:col-span-3 rounded-xl border border-slate-800 bg-slate-900 flex flex-col min-h-0">
          {/* Projects Section (ChatGPT-style) */}
          <div className="p-3 border-b border-slate-800 space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                <FolderKanban className="w-3.5 h-3.5 text-cyan-400" />
                <span>Projects</span>
              </span>
              <button
                onClick={openNewProjectModal}
                disabled={streaming}
                className="inline-flex items-center gap-1 rounded-md bg-cyan-600/20 hover:bg-cyan-600/30 border border-cyan-500/40 px-2 py-1 text-[11px] font-medium text-cyan-300 disabled:opacity-50"
              >
                <FolderPlus className="w-3 h-3" />
                <span>New Project</span>
              </button>
            </div>

            <div className="max-h-44 overflow-y-auto space-y-1 pr-0.5">
              <button
                type="button"
                onClick={() => handleSelectWorkspace(null)}
                className={`w-full flex items-center justify-between rounded-lg px-2.5 py-1.5 text-xs transition ${
                  activeWorkspaceId === null
                    ? 'bg-slate-800 text-emerald-400 border border-emerald-500/30'
                    : 'text-slate-300 hover:bg-slate-800/50 border border-transparent'
                }`}
              >
                <span className="flex items-center gap-1.5 truncate">
                  <Globe className="w-3.5 h-3.5 shrink-0" />
                  <span className="truncate">Semua Chat / Global</span>
                </span>
                <span className="text-[10px] font-mono text-slate-500">{conversations.length}</span>
              </button>

              {workspaces.map(ws => {
                const menuKey = `ws-${ws.id}`
                const isMenuOpen = openMenuKey === menuKey
                return (
                  <div
                    key={ws.id}
                    onClick={() => handleSelectWorkspace(ws)}
                    className={`relative group flex items-center justify-between gap-1.5 rounded-lg px-2.5 py-1.5 cursor-pointer border transition ${
                      activeWorkspaceId === ws.id
                        ? 'bg-slate-800 border-cyan-500/40 text-white'
                        : 'border-transparent hover:bg-slate-800/50 text-slate-300'
                    }`}
                  >
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-1.5">
                        <FolderKanban className="w-3.5 h-3.5 text-cyan-400 shrink-0" />
                        <span className="text-xs font-medium truncate">{ws.name}</span>
                      </div>
                      <div className="flex flex-wrap items-center gap-1 mt-0.5 text-[10px] text-slate-400 font-mono">
                        {ws.context_mode === 'global' && (
                          <span className="text-emerald-400">Global DB</span>
                        )}
                        {ws.project_db_name && (
                          <span className="px-1 rounded bg-emerald-950/60 text-emerald-300 border border-emerald-800/50 truncate max-w-[110px]">
                            {ws.project_db_name}
                          </span>
                        )}
                        {(ws.repository || ws.project_repository) && (
                          <span className="px-1 rounded bg-purple-950/60 text-purple-300 border border-purple-800/50 truncate max-w-[100px]">
                            {ws.repository || ws.project_repository}
                          </span>
                        )}
                      </div>
                    </div>

                    <button
                      type="button"
                      onClick={e => {
                        e.stopPropagation()
                        setOpenMenuKey(isMenuOpen ? null : menuKey)
                      }}
                      className="p-1 rounded text-slate-400 hover:text-white hover:bg-slate-700/60"
                      title="Opsi Project"
                    >
                      <MoreHorizontal className="w-3.5 h-3.5" />
                    </button>

                    {isMenuOpen && (
                      <div
                        onClick={e => e.stopPropagation()}
                        className="absolute right-1 top-8 z-30 w-44 rounded-lg border border-slate-700 bg-slate-950 shadow-xl py-1 text-xs"
                      >
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuKey(null)
                            handleNewChat(ws)
                          }}
                          className="w-full px-3 py-1.5 text-left text-slate-200 hover:bg-slate-800 flex items-center gap-2"
                        >
                          <Plus className="w-3.5 h-3.5 text-emerald-400" />
                          <span>Chat Baru di Project</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuKey(null)
                            openEditWorkspaceModal(ws)
                          }}
                          className="w-full px-3 py-1.5 text-left text-slate-200 hover:bg-slate-800 flex items-center gap-2"
                        >
                          <Pencil className="w-3.5 h-3.5 text-cyan-400" />
                          <span>Edit / Link DB & Repo</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuKey(null)
                            setAlsoDeleteDbProject(false)
                            setDeleteConfirmText('')
                            setDeleteTargetWs(ws)
                          }}
                          className="w-full px-3 py-1.5 text-left text-red-400 hover:bg-red-950/50 flex items-center gap-2"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                          <span>Delete Project</span>
                        </button>
                      </div>
                    )}
                  </div>
                )
              })}
            </div>
          </div>

          {/* Chats Section */}
          <div className="p-3 border-b border-slate-800 flex items-center justify-between gap-2">
            <span className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider truncate">
              {activeWorkspace ? `Chats: ${activeWorkspace.name}` : 'Riwayat Chat'}
            </span>
            <button
              onClick={() => handleNewChat()}
              disabled={streaming}
              className="inline-flex items-center gap-1 rounded-md bg-emerald-600 hover:bg-emerald-500 px-2.5 py-1 text-xs font-medium text-white disabled:opacity-50 shrink-0"
            >
              <Plus className="w-3.5 h-3.5" />
              <span>Chat Baru</span>
            </button>
          </div>
          <div className="flex-1 overflow-y-auto p-2 space-y-1">
            {filteredConversations.length === 0 ? (
              <div className="text-center py-6 px-3 text-xs text-slate-500">
                Belum ada percakapan{activeWorkspace ? ` di project "${activeWorkspace.name}"` : ''}.
              </div>
            ) : (
              filteredConversations.map(c => {
                const cMenuKey = `conv-${c.id}`
                const isCMenuOpen = openMenuKey === cMenuKey
                return (
                  <div
                    key={c.id}
                    onClick={() => openConversation(c.id)}
                    className={`relative group flex items-start justify-between gap-1.5 rounded-lg p-2.5 cursor-pointer border transition ${
                      activeConvId === c.id
                        ? 'bg-slate-800 border-emerald-500/40 text-white'
                        : 'border-transparent hover:bg-slate-800/50 text-slate-300'
                    }`}
                  >
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-1.5">
                        <MessageSquare className="w-3.5 h-3.5 text-emerald-400 shrink-0" />
                        <p className="text-xs font-medium truncate">{c.title}</p>
                      </div>
                      <div className="flex flex-wrap items-center gap-1 mt-1 text-[10px] text-slate-400 font-mono">
                        <span>{c.model}</span>
                        {c.project_name && (
                          <span className="px-1 rounded bg-cyan-950/60 text-cyan-300 border border-cyan-800/50 truncate max-w-[100px]">
                            {c.project_name}
                          </span>
                        )}
                        {c.repository && (
                          <span className="px-1 rounded bg-purple-950/60 text-purple-300 border border-purple-800/50 truncate max-w-[90px]">
                            {c.repository}
                          </span>
                        )}
                        {(!c.project_name && !c.repository && c.context_mode === 'global') && (
                          <span className="text-emerald-400">Global</span>
                        )}
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={e => {
                        e.stopPropagation()
                        setOpenMenuKey(isCMenuOpen ? null : cMenuKey)
                      }}
                      className="p-1 rounded text-slate-400 hover:text-white hover:bg-slate-700/60 shrink-0"
                    >
                      <MoreHorizontal className="w-3.5 h-3.5" />
                    </button>

                    {isCMenuOpen && (
                      <div
                        onClick={e => e.stopPropagation()}
                        className="absolute right-1 top-8 z-30 w-36 rounded-lg border border-slate-700 bg-slate-950 shadow-xl py-1 text-xs"
                      >
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuKey(null)
                            setRenameTargetConv(c)
                            setRenameTitle(c.title)
                          }}
                          className="w-full px-3 py-1.5 text-left text-slate-200 hover:bg-slate-800 flex items-center gap-2"
                        >
                          <Pencil className="w-3 h-3 text-cyan-400" />
                          <span>Rename</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setOpenMenuKey(null)
                            handleDeleteConversation(c.id)
                          }}
                          className="w-full px-3 py-1.5 text-left text-red-400 hover:bg-red-950/50 flex items-center gap-2"
                        >
                          <Trash2 className="w-3 h-3" />
                          <span>Delete</span>
                        </button>
                      </div>
                    )}
                  </div>
                )
              })
            )}
          </div>
        </div>

        {/* Right Area: Context Connection Toolbar + Messages + Input */}
        <div className="lg:col-span-9 rounded-xl border border-slate-800 bg-slate-900 flex flex-col min-h-0">
          {/* Chat Context Toolbar */}
          <div className="p-3 border-b border-slate-800 bg-slate-900/80 flex flex-wrap items-center gap-2.5">
            <div className="flex items-center gap-1.5">
              <label className="text-[11px] text-slate-400 font-medium">Model:</label>
              <select
                value={selectedModel}
                onChange={e => setSelectedModel(e.target.value)}
                disabled={streaming}
                className="rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-xs text-white focus:outline-none focus:border-emerald-500"
              >
                {availableModels.length === 0 ? (
                  <option value={selectedModel}>{selectedModel}</option>
                ) : (
                  availableModels.map(m => (
                    <option key={m.name} value={m.name}>
                      {m.name} ({formatBytes(m.size)})
                    </option>
                  ))
                )}
              </select>
            </div>

            <div className="flex items-center gap-1.5">
              <Globe className="w-3.5 h-3.5 text-emerald-400" />
              <label className="text-[11px] text-slate-400 font-medium">Koneksi:</label>
              <select
                value={contextMode}
                onChange={e => setContextMode(e.target.value as 'global' | 'linked' | 'none')}
                disabled={streaming}
                className="rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-xs text-white focus:outline-none focus:border-emerald-500"
              >
                <option value="global">Seluruh Database & Repo (Global)</option>
                <option value="linked">Link Project DB / Repository</option>
                <option value="none">Mode Umum (Tanpa DB)</option>
              </select>
            </div>

            {contextMode === 'linked' && (
              <>
                <div className="flex items-center gap-1.5">
                  <Database className="w-3.5 h-3.5 text-cyan-400" />
                  <select
                    value={selectedProjectId}
                    onChange={e => {
                      const val = e.target.value
                      setSelectedProjectId(val)
                      const proj = projects.find(p => String(p.id) === val)
                      if (proj?.repository && !selectedRepo) {
                        setSelectedRepo(proj.repository)
                      }
                    }}
                    disabled={streaming}
                    className="rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-xs text-white focus:outline-none focus:border-emerald-500 max-w-[180px]"
                  >
                    <option value="">-- Project DB --</option>
                    {projects.map(p => (
                      <option key={p.id} value={String(p.id)}>
                        {p.name} ({p.db_name})
                      </option>
                    ))}
                  </select>
                </div>

                <div className="flex items-center gap-1.5">
                  <GitBranch className="w-3.5 h-3.5 text-purple-400" />
                  <select
                    value={selectedRepo}
                    onChange={e => {
                      const val = e.target.value
                      setSelectedRepo(val)
                      const repoObj = repositories.find(r => r.name === val)
                      if (repoObj?.linked_project?.id && !selectedProjectId) {
                        setSelectedProjectId(String(repoObj.linked_project.id))
                      }
                    }}
                    disabled={streaming}
                    className="rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-xs text-white focus:outline-none focus:border-emerald-500 max-w-[160px]"
                  >
                    <option value="">-- Repository --</option>
                    {repositories.map(r => (
                      <option key={r.name} value={r.name}>
                        {r.name}{r.linked_project ? ` (→ ${r.linked_project.db_name})` : ''}
                      </option>
                    ))}
                  </select>
                </div>

                {needsRepoLinkAction && (
                  <button
                    type="button"
                    onClick={handleLinkRepoToProject}
                    disabled={linkingBusy}
                    title={`Hubungkan repository "${selectedRepo}" ke project DB "${selectedProject?.name}" dan sync .env`}
                    className="inline-flex items-center gap-1 rounded bg-purple-600/25 hover:bg-purple-600/40 border border-purple-500/50 px-2.5 py-1 text-[11px] font-medium text-purple-200"
                  >
                    {linkingBusy ? <Loader2 className="w-3 h-3 animate-spin" /> : <Link2 className="w-3 h-3" />}
                    <span>Link Repo ↔ DB</span>
                  </button>
                )}
              </>
            )}

            {contextMode !== 'none' && (
              <button
                type="button"
                onClick={handleInspectContext}
                className="inline-flex items-center gap-1 rounded border border-slate-700 bg-slate-950 hover:bg-slate-800 px-2 py-1 text-[11px] text-cyan-300 ml-auto"
              >
                <Eye className="w-3 h-3" />
                <span>Lihat Konteks</span>
              </button>
            )}
          </div>

          {/* Notices */}
          {!statusLoading && !status?.online && (
            <div className="mx-4 mt-3 p-3 rounded-lg border border-amber-800/70 bg-amber-950/40 text-xs text-amber-200 flex flex-wrap items-center justify-between gap-2">
              <div>
                <strong>Server Ollama belum berjalan</strong> di{' '}
                <span className="font-mono">{status?.base_url}</span>.
                {status?.local_disk_models && status.local_disk_models.length > 0 && (
                  <span className="ml-1">
                    Model di disk:{' '}
                    <span className="font-mono text-emerald-300">
                      {status.local_disk_models.map(m => m.name).join(', ')}
                    </span>.
                  </span>
                )}
              </div>
              {status?.is_local && canManageOllama && (
                <button
                  onClick={handleStartOllama}
                  disabled={startingDaemon}
                  className="rounded bg-amber-600 hover:bg-amber-500 px-2.5 py-1 text-[11px] font-medium text-white"
                >
                  {startingDaemon ? 'Menyalakan...' : 'Nyalakan Ollama Sekarang'}
                </button>
              )}
            </div>
          )}

          {successMsg && (
            <div className="mx-4 mt-3 p-3 rounded-lg border border-emerald-800 bg-emerald-950/50 text-xs text-emerald-200 flex items-center justify-between gap-2">
              <span>{successMsg}</span>
              <button onClick={() => setSuccessMsg(null)} className="text-emerald-300 hover:text-white">
                <X className="w-4 h-4" />
              </button>
            </div>
          )}

          {errorMsg && (
            <div className="mx-4 mt-3 p-3 rounded-lg border border-red-900 bg-red-950/60 text-xs text-red-200 flex items-center justify-between gap-2">
              <span>{errorMsg}</span>
              <button onClick={() => setErrorMsg(null)} className="text-red-300 hover:text-white">
                <X className="w-4 h-4" />
              </button>
            </div>
          )}

          {/* Chat Messages */}
          <div className="flex-1 overflow-y-auto p-4 space-y-4">
            {messages.length === 0 ? (
              <div className="h-full flex flex-col items-center justify-center text-center max-w-2xl mx-auto py-6">
                <div className="w-12 h-12 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-center mb-3">
                  <Sparkles className="w-6 h-6 text-emerald-400" />
                </div>
                <h3 className="text-base font-bold text-white">
                  {activeWorkspace ? `${activeWorkspace.name} • ${selectedModel}` : `Local LLM (${selectedModel})`}
                </h3>
                <p className="text-xs text-slate-400 mt-1 max-w-lg">
                  {contextMode === 'global'
                    ? `Terhubung ke seluruh database proyek (${projects.length} proyek) dan repository (${repositories.length} repo) yang Anda akses.`
                    : contextMode === 'linked' && (selectedProject || selectedRepo)
                      ? `Terhubung ke ${selectedProject ? `DB "${selectedProject.db_name}"` : ''}${selectedProject && selectedRepo ? ' & ' : ''}${selectedRepo ? `Repository "${selectedRepo}"` : ''}.`
                      : 'Mode chat umum lokal via Ollama tanpa mengirimkan skema database.'}
                </p>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-6 w-full text-left">
                  {quickPrompts.map((qp, idx) => (
                    <button
                      key={idx}
                      onClick={() => sendMessage(qp.prompt)}
                      disabled={streaming}
                      className="rounded-xl border border-slate-800 bg-slate-950/80 hover:border-emerald-500/50 hover:bg-slate-800/60 p-3 transition"
                    >
                      <p className="text-xs font-semibold text-emerald-400 mb-1">{qp.title}</p>
                      <p className="text-[11px] text-slate-400 line-clamp-3">{qp.prompt}</p>
                    </button>
                  ))}
                </div>
              </div>
            ) : (
              messages.map((m, idx) => {
                const isUser = m.role === 'user'
                const blocks = parseMessageBlocks(m.content || '')
                const isLastStreaming = streaming && idx === messages.length - 1 && !isUser

                return (
                  <div key={m.id} className={`flex gap-3 ${isUser ? 'justify-end' : 'justify-start'}`}>
                    {!isUser && (
                      <div className="w-8 h-8 rounded-lg bg-emerald-500/15 border border-emerald-500/30 flex items-center justify-center shrink-0 mt-0.5">
                        <Bot className="w-4 h-4 text-emerald-400" />
                      </div>
                    )}
                    <div
                      className={`max-w-[85%] rounded-xl px-4 py-3 text-sm space-y-2 ${
                        isUser
                          ? 'bg-emerald-600/20 border border-emerald-500/30 text-slate-100'
                          : 'bg-slate-950 border border-slate-800 text-slate-200'
                      }`}
                    >
                      {blocks.length === 0 && isLastStreaming && (
                        <div className="flex items-center gap-2 text-xs text-slate-400">
                          <Loader2 className="w-3.5 h-3.5 animate-spin text-emerald-400" />
                          <span>Model {m.model || selectedModel} sedang berpikir...</span>
                        </div>
                      )}

                      {blocks.map((b, bIdx) => {
                        if (b.type === 'text') {
                          return (
                            <div key={bIdx} className="whitespace-pre-wrap leading-relaxed text-[13px]">
                              {b.value}
                            </div>
                          )
                        }

                        const blockKey = `${m.id}-${bIdx}`
                        const isSql = b.lang === 'sql' || b.lang === 'pgsql' || b.lang === 'postgresql'
                        const sqlState = sqlResults[blockKey]
                        const blockTargetProj =
                          sqlBlockProject[blockKey] || selectedProjectId || (projects[0]?.id ? String(projects[0].id) : '')

                        return (
                          <div key={bIdx} className="rounded-lg border border-slate-800 bg-slate-900 overflow-hidden my-2">
                            <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5 bg-slate-800/70 border-b border-slate-800 text-[11px] font-mono text-slate-400">
                              <span>{b.lang || 'code'}</span>
                              <div className="flex flex-wrap items-center gap-2">
                                {isSql && projects.length > 0 && (
                                  <>
                                    {!selectedProjectId && (
                                      <select
                                        value={blockTargetProj}
                                        onChange={e =>
                                          setSqlBlockProject(prev => ({ ...prev, [blockKey]: e.target.value }))
                                        }
                                        className="rounded border border-slate-700 bg-slate-950 px-1.5 py-0.5 text-[10px] text-slate-200"
                                      >
                                        {projects.map(p => (
                                          <option key={p.id} value={String(p.id)}>
                                            {p.db_name}
                                          </option>
                                        ))}
                                      </select>
                                    )}
                                    <button
                                      type="button"
                                      onClick={() => handleRunSql(blockKey, b.value)}
                                      disabled={sqlState?.loading}
                                      className="inline-flex items-center gap-1 rounded bg-cyan-600/20 hover:bg-cyan-600/30 border border-cyan-500/40 px-2 py-0.5 text-[11px] text-cyan-300"
                                    >
                                      {sqlState?.loading ? (
                                        <Loader2 className="w-3 h-3 animate-spin" />
                                      ) : (
                                        <Play className="w-3 h-3" />
                                      )}
                                      <span>Jalankan (Read-Only)</span>
                                    </button>
                                  </>
                                )}
                                <button
                                  type="button"
                                  onClick={() => copyText(blockKey, b.value)}
                                  className="inline-flex items-center gap-1 text-slate-300 hover:text-white"
                                >
                                  {copiedKey === blockKey ? (
                                    <>
                                      <Check className="w-3 h-3 text-emerald-400" />
                                      <span className="text-emerald-400">Disalin</span>
                                    </>
                                  ) : (
                                    <>
                                      <Copy className="w-3 h-3" />
                                      <span>Salin</span>
                                    </>
                                  )}
                                </button>
                              </div>
                            </div>
                            <pre className="p-3 text-xs font-mono text-emerald-200 overflow-x-auto">
                              <code>{b.value}</code>
                            </pre>

                            {sqlState?.error && (
                              <div className="p-2.5 border-t border-red-900/60 bg-red-950/50 text-xs text-red-300">
                                {sqlState.error}
                              </div>
                            )}
                            {sqlState?.data && (
                              <div className="border-t border-slate-800 bg-slate-950 p-2.5 space-y-2">
                                <div className="flex items-center justify-between text-[11px] text-slate-400">
                                  <span className="inline-flex items-center gap-1 text-emerald-400">
                                    <Table2 className="w-3 h-3" />
                                    {sqlState.data.row_count} baris ({sqlState.data.elapsed_ms} ms)
                                    {sqlState.data.truncated ? ' • dibatasi 100 baris pertama' : ''}
                                  </span>
                                </div>
                                {sqlState.data.rows.length > 0 ? (
                                  <div className="overflow-x-auto max-h-60">
                                    <table className="w-full text-left text-[11px] font-mono">
                                      <thead className="border-b border-slate-800 text-slate-400">
                                        <tr>
                                          {sqlState.data.columns.map(col => (
                                            <th key={col} className="py-1 pr-3 whitespace-nowrap">
                                              {col}
                                            </th>
                                          ))}
                                        </tr>
                                      </thead>
                                      <tbody className="divide-y divide-slate-800/60 text-slate-200">
                                        {sqlState.data.rows.map((r, rIdx) => (
                                          <tr key={rIdx}>
                                            {sqlState.data!.columns.map(col => (
                                              <td key={col} className="py-1 pr-3 whitespace-nowrap max-w-xs truncate">
                                                {r[col] === null
                                                  ? 'NULL'
                                                  : typeof r[col] === 'object'
                                                    ? JSON.stringify(r[col])
                                                    : String(r[col])}
                                              </td>
                                            ))}
                                          </tr>
                                        ))}
                                      </tbody>
                                    </table>
                                  </div>
                                ) : (
                                  <p className="text-[11px] text-slate-500">Query berhasil dijalankan (0 baris).</p>
                                )}
                              </div>
                            )}
                          </div>
                        )
                      })}

                      {!isUser && m.meta && (m.meta.tokens_per_sec || m.meta.eval_count) && (
                        <div className="pt-1 border-t border-slate-800/80 flex items-center gap-3 text-[10px] font-mono text-slate-500">
                          <span>Model: {m.model || selectedModel}</span>
                          {m.meta.eval_count ? <span>{m.meta.eval_count} token</span> : null}
                          {m.meta.tokens_per_sec ? <span>{m.meta.tokens_per_sec} tok/s</span> : null}
                          {m.meta.total_duration_ms ? <span>{(m.meta.total_duration_ms / 1000).toFixed(1)}s</span> : null}
                        </div>
                      )}
                    </div>
                    {isUser && (
                      <div className="w-8 h-8 rounded-lg bg-slate-800 border border-slate-700 flex items-center justify-center shrink-0 mt-0.5">
                        <UserIcon className="w-4 h-4 text-slate-300" />
                      </div>
                    )}
                  </div>
                )
              })
            )}
            <div ref={chatBottomRef} />
          </div>

          {/* Composer */}
          <div className="p-3 border-t border-slate-800 bg-slate-900">
            <div className="flex items-end gap-2">
              <textarea
                rows={2}
                value={input}
                onChange={e => setInput(e.target.value)}
                onKeyDown={e => {
                  if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault()
                    sendMessage()
                  }
                }}
                placeholder={
                  contextMode === 'global'
                    ? 'Tanya apa saja tentang seluruh database, tabel, & repository... (Enter kirim, Shift+Enter baris baru)'
                    : selectedProject
                      ? `Tanya atau minta SQL untuk ${selectedProject.name} (${selectedProject.db_name})...`
                      : selectedRepo
                        ? `Tanya tentang repository ${selectedRepo}...`
                        : 'Ketik pesan untuk Local LLM Ollama...'
                }
                disabled={streaming}
                className="flex-1 rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-emerald-500 resize-none"
              />
              {streaming ? (
                <button
                  type="button"
                  onClick={stopStreaming}
                  className="h-[58px] px-4 rounded-lg bg-red-600 hover:bg-red-500 text-white text-xs font-medium inline-flex items-center gap-1.5 shrink-0"
                >
                  <Square className="w-4 h-4" />
                  <span>Stop</span>
                </button>
              ) : (
                <button
                  type="button"
                  onClick={() => sendMessage()}
                  disabled={!input.trim()}
                  className="h-[58px] px-4 rounded-lg bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 text-white text-xs font-medium inline-flex items-center gap-1.5 shrink-0"
                >
                  <Send className="w-4 h-4" />
                  <span>Kirim</span>
                </button>
              )}
            </div>
          </div>
        </div>
      </div>

      {/* Modal: + New Project / Edit Project (ChatGPT-style + Create Real PG DB Project) */}
      {showProjectModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <div className="w-full max-w-xl rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-4 max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between border-b border-slate-800 pb-3">
              <div className="flex items-center gap-2">
                <FolderPlus className="w-5 h-5 text-cyan-400" />
                <h3 className="font-bold text-white">
                  {editingWorkspace ? `Edit Project: ${editingWorkspace.name}` : 'New Project (Ollama & Database)'}
                </h3>
              </div>
              <button onClick={() => setShowProjectModal(false)} className="text-slate-400 hover:text-white">
                <X className="w-5 h-5" />
              </button>
            </div>

            {!editingWorkspace && canManageProjects && (
              <div className="grid grid-cols-2 gap-2 p-1 rounded-lg bg-slate-950 border border-slate-800 text-xs">
                <button
                  type="button"
                  onClick={() => setProjectModalTab('workspace')}
                  className={`py-1.5 px-3 rounded-md font-medium transition ${
                    projectModalTab === 'workspace' ? 'bg-slate-800 text-cyan-300' : 'text-slate-400 hover:text-white'
                  }`}
                >
                  Link Project / Repo yang Ada
                </button>
                <button
                  type="button"
                  onClick={() => setProjectModalTab('new_db')}
                  className={`py-1.5 px-3 rounded-md font-medium transition ${
                    projectModalTab === 'new_db' ? 'bg-slate-800 text-emerald-300' : 'text-slate-400 hover:text-white'
                  }`}
                >
                  + Buat Project DB PostgreSQL Baru
                </button>
              </div>
            )}

            {projectModalTab === 'workspace' ? (
              <form onSubmit={handleSaveWorkspace} className="space-y-3 text-xs">
                <div>
                  <label className="block font-medium text-slate-300 mb-1">Nama Project</label>
                  <input
                    required
                    value={wsForm.name}
                    onChange={e => setWsForm({ ...wsForm, name: e.target.value })}
                    placeholder="Contoh: Analitik SmartRoom / Proyek IoT"
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-white focus:outline-none focus:border-cyan-500"
                  />
                </div>

                <div>
                  <label className="block font-medium text-slate-300 mb-1">Mode Koneksi Konteks</label>
                  <select
                    value={wsForm.context_mode}
                    onChange={e => setWsForm({ ...wsForm, context_mode: e.target.value as any })}
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-white"
                  >
                    <option value="global">Global — Terhubung ke Seluruh Database & Repository</option>
                    <option value="linked">Linked — Hubungkan ke Project DB &/atau Repository Tertentu</option>
                    <option value="none">Umum — Tanpa Konteks Database</option>
                  </select>
                </div>

                {wsForm.context_mode === 'linked' && (
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 rounded-lg border border-slate-800 bg-slate-950">
                    <div>
                      <label className="block text-[11px] font-medium text-cyan-300 mb-1">
                        Hubungkan ke Project DB
                      </label>
                      <select
                        value={wsForm.project_id}
                        onChange={e => {
                          const val = e.target.value
                          const proj = projects.find(p => String(p.id) === val)
                          setWsForm(prev => ({
                            ...prev,
                            project_id: val,
                            repository: prev.repository || proj?.repository || ''
                          }))
                        }}
                        className="w-full rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-white"
                      >
                        <option value="">(Tidak pilih DB)</option>
                        {projects.map(p => (
                          <option key={p.id} value={String(p.id)}>
                            {p.name} ({p.db_name})
                          </option>
                        ))}
                      </select>
                    </div>
                    <div>
                      <label className="block text-[11px] font-medium text-purple-300 mb-1">
                        Hubungkan ke Repository
                      </label>
                      <select
                        value={wsForm.repository}
                        onChange={e => {
                          const val = e.target.value
                          const repoObj = repositories.find(r => r.name === val)
                          setWsForm(prev => ({
                            ...prev,
                            repository: val,
                            project_id: prev.project_id || (repoObj?.linked_project?.id ? String(repoObj.linked_project.id) : '')
                          }))
                        }}
                        className="w-full rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-white"
                      >
                        <option value="">(Tidak pilih Repo)</option>
                        {repositories.map(r => (
                          <option key={r.name} value={r.name}>
                            {r.name}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>
                )}

                <div>
                  <label className="block font-medium text-slate-300 mb-1">Model Default Project</label>
                  <select
                    value={wsForm.model}
                    onChange={e => setWsForm({ ...wsForm, model: e.target.value })}
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-white"
                  >
                    {availableModels.length === 0 ? (
                      <option value={wsForm.model || 'qwen2.5:1.5b'}>{wsForm.model || 'qwen2.5:1.5b'}</option>
                    ) : (
                      availableModels.map(m => (
                        <option key={m.name} value={m.name}>
                          {m.name}
                        </option>
                      ))
                    )}
                  </select>
                </div>

                <div>
                  <label className="block font-medium text-slate-300 mb-1">
                    Custom Instructions (ala ChatGPT Project)
                  </label>
                  <textarea
                    rows={3}
                    value={wsForm.system_prompt}
                    onChange={e => setWsForm({ ...wsForm, system_prompt: e.target.value })}
                    placeholder="Opsional: instruksi khusus untuk semua chat di dalam project ini..."
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-white focus:outline-none focus:border-cyan-500"
                  />
                </div>

                <div className="flex justify-end gap-2 pt-2 border-t border-slate-800">
                  <button
                    type="button"
                    onClick={() => setShowProjectModal(false)}
                    className="px-3 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={projectModalBusy}
                    className="px-4 py-1.5 rounded-lg bg-cyan-600 hover:bg-cyan-500 text-white font-medium disabled:opacity-50"
                  >
                    {projectModalBusy ? 'Menyimpan...' : editingWorkspace ? 'Simpan Perubahan' : 'Buat Project'}
                  </button>
                </div>
              </form>
            ) : (
              <form onSubmit={handleCreateRealDbProject} className="space-y-3 text-xs">
                <div className="p-2.5 rounded-lg border border-emerald-800/60 bg-emerald-950/30 text-[11px] text-emerald-200">
                  Membuat database PostgreSQL + role baru di server sekaligus membuat Project Workspace di sidebar Ollama.
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">Nama Project</label>
                    <input
                      required
                      value={newDbForm.name}
                      onChange={e => {
                        const val = e.target.value
                        setNewDbForm(prev => ({
                          ...prev,
                          name: val,
                          slug: toSlug(val),
                          db_name: toPgIdent(val) ? `${toPgIdent(val)}_db` : '',
                          db_user: toPgIdent(val) ? `${toPgIdent(val)}_usr` : ''
                        }))
                      }}
                      placeholder="Contoh: Smart Sensor Hub"
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-white"
                    />
                  </div>
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">Slug</label>
                    <input
                      required
                      pattern="^[a-z][a-z0-9-]{2,40}$"
                      value={newDbForm.slug}
                      onChange={e => setNewDbForm({ ...newDbForm, slug: e.target.value })}
                      placeholder="smart-sensor-hub"
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-white font-mono"
                    />
                  </div>
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">Nama Database (PostgreSQL)</label>
                    <input
                      required
                      pattern="^[a-z][a-z0-9_]{2,40}$"
                      value={newDbForm.db_name}
                      onChange={e => setNewDbForm({ ...newDbForm, db_name: e.target.value })}
                      placeholder="smart_sensor_db"
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-white font-mono"
                    />
                  </div>
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">User DB</label>
                    <input
                      required
                      pattern="^[a-z][a-z0-9_]{2,40}$"
                      value={newDbForm.db_user}
                      onChange={e => setNewDbForm({ ...newDbForm, db_user: e.target.value })}
                      placeholder="smart_sensor_usr"
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-white font-mono"
                    />
                  </div>
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">Template Skema</label>
                    <select
                      value={newDbForm.template_id}
                      onChange={e => setNewDbForm({ ...newDbForm, template_id: e.target.value })}
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-white"
                    >
                      {templates.map(t => (
                        <option key={t.id} value={String(t.id)}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="block font-medium text-slate-300 mb-1">Hubungkan Repository (Opsional)</label>
                    <select
                      value={newDbForm.repository}
                      onChange={e => setNewDbForm({ ...newDbForm, repository: e.target.value })}
                      className="w-full rounded-md border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-white"
                    >
                      <option value="">(Tanpa Repository)</option>
                      {repositories.map(r => (
                        <option key={r.name} value={r.name}>
                          {r.name}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>

                <div>
                  <label className="block font-medium text-slate-300 mb-1">Deskripsi (Opsional)</label>
                  <input
                    value={newDbForm.description}
                    onChange={e => setNewDbForm({ ...newDbForm, description: e.target.value })}
                    placeholder="Catatan singkat proyek..."
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-white"
                  />
                </div>

                <div className="flex justify-end gap-2 pt-2 border-t border-slate-800">
                  <button
                    type="button"
                    onClick={() => setShowProjectModal(false)}
                    className="px-3 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={projectModalBusy}
                    className="px-4 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-medium disabled:opacity-50"
                  >
                    {projectModalBusy ? 'Membuat Database...' : 'Buat DB & Project AI'}
                  </button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}

      {/* Modal: Delete Project (ChatGPT-style + Optional Real DB Project Delete) */}
      {deleteTargetWs && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <form
            onSubmit={handleConfirmDeleteWorkspace}
            className="w-full max-w-md rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-4 text-xs"
          >
            <div className="flex items-center justify-between border-b border-slate-800 pb-3">
              <h3 className="font-bold text-red-400 text-sm">Delete Project "{deleteTargetWs.name}"?</h3>
              <button type="button" onClick={() => setDeleteTargetWs(null)} className="text-slate-400 hover:text-white">
                <X className="w-4 h-4" />
              </button>
            </div>

            <p className="text-slate-300 leading-relaxed">
              Tindakan ini akan menghapus project workspace beserta seluruh riwayat percakapan di dalamnya.
            </p>

            {deleteTargetWs.project_id && canManageProjects && (
              <div className="p-3 rounded-lg border border-red-900/60 bg-red-950/30 space-y-2">
                <label className="flex items-start gap-2 cursor-pointer text-red-200">
                  <input
                    type="checkbox"
                    checked={alsoDeleteDbProject}
                    onChange={e => {
                      setAlsoDeleteDbProject(e.target.checked)
                      setDeleteConfirmText('')
                    }}
                    className="mt-0.5 rounded border-red-700 bg-slate-950 text-red-500"
                  />
                  <span>
                    <strong>Hapus juga Project Database PostgreSQL</strong> (
                    <span className="font-mono text-red-300">{deleteTargetWs.project_db_name}</span>) beserta seluruh tabel & datanya dari server!
                  </span>
                </label>

                {alsoDeleteDbProject && (
                  <div>
                    <label className="block text-[11px] text-red-300 mb-1">
                      Ketik <span className="font-mono font-bold">{deleteTargetWs.project_slug || deleteTargetWs.project_db_name}</span> untuk konfirmasi:
                    </label>
                    <input
                      required
                      value={deleteConfirmText}
                      onChange={e => setDeleteConfirmText(e.target.value)}
                      placeholder={deleteTargetWs.project_slug || deleteTargetWs.project_db_name || ''}
                      className="w-full rounded-md border border-red-800 bg-slate-950 px-2.5 py-1.5 text-white font-mono"
                    />
                  </div>
                )}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-2 border-t border-slate-800">
              <button
                type="button"
                onClick={() => setDeleteTargetWs(null)}
                className="px-3 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800"
              >
                Batal
              </button>
              <button
                type="submit"
                disabled={
                  deletingProject ||
                  (alsoDeleteDbProject &&
                    deleteConfirmText !== (deleteTargetWs.project_slug || deleteTargetWs.project_db_name || ''))
                }
                className="px-4 py-1.5 rounded-lg bg-red-600 hover:bg-red-500 text-white font-medium disabled:opacity-50"
              >
                {deletingProject ? 'Menghapus...' : 'Delete Project'}
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Modal: Rename Chat */}
      {renameTargetConv && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <form
            onSubmit={handleRenameConversation}
            className="w-full max-w-sm rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-3 text-xs"
          >
            <h3 className="font-bold text-white text-sm">Ganti Nama Chat</h3>
            <input
              required
              value={renameTitle}
              onChange={e => setRenameTitle(e.target.value)}
              className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-white"
            />
            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setRenameTargetConv(null)}
                className="px-3 py-1.5 rounded-lg border border-slate-700 text-slate-300"
              >
                Batal
              </button>
              <button type="submit" className="px-4 py-1.5 rounded-lg bg-emerald-600 text-white font-medium">
                Simpan
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Modal: Model Manager */}
      {showModelsModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <div className="w-full max-w-2xl rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-4 max-h-[88vh] overflow-y-auto">
            <div className="flex items-center justify-between border-b border-slate-800 pb-3">
              <div className="flex items-center gap-2">
                <Cpu className="w-5 h-5 text-cyan-400" />
                <h3 className="font-bold text-white">Kelola Model Ollama Lokal</h3>
              </div>
              <button onClick={() => setShowModelsModal(false)} className="text-slate-400 hover:text-white">
                <X className="w-5 h-5" />
              </button>
            </div>

            <div>
              <p className="text-xs font-semibold text-slate-300 mb-2">Model Terpasang ({availableModels.length})</p>
              {availableModels.length === 0 ? (
                <p className="text-xs text-slate-500 py-3">Belum ada model terpasang atau Ollama belum aktif.</p>
              ) : (
                <div className="space-y-2">
                  {availableModels.map(m => (
                    <div
                      key={m.name}
                      className="flex items-center justify-between gap-3 rounded-lg border border-slate-800 bg-slate-950 p-3"
                    >
                      <div className="min-w-0">
                        <div className="flex items-center gap-2">
                          <span className="font-mono text-xs font-semibold text-white">{m.name}</span>
                          {m.name === status?.default_model && (
                            <span className="px-1.5 py-0.5 rounded text-[10px] bg-emerald-500/20 text-emerald-300 border border-emerald-500/40">
                              Default
                            </span>
                          )}
                          {m.details?.parameter_size && (
                            <span className="px-1.5 py-0.5 rounded text-[10px] bg-slate-800 text-slate-300">
                              {m.details.parameter_size}
                            </span>
                          )}
                        </div>
                        <p className="text-[11px] text-slate-400 mt-0.5">
                          Ukuran: {formatBytes(m.size)}
                          {m.details?.quantization_level ? ` • Quant: ${m.details.quantization_level}` : ''}
                        </p>
                      </div>
                      <div className="flex items-center gap-1.5 shrink-0">
                        <button
                          onClick={() => {
                            setSelectedModel(m.name)
                            setShowModelsModal(false)
                          }}
                          className="px-2.5 py-1 rounded bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/40 text-[11px] text-emerald-300"
                        >
                          Pakai
                        </button>
                        {status?.online && (
                          <button
                            onClick={() => handleShowModel(m.name)}
                            className="p-1.5 rounded border border-slate-700 hover:bg-slate-800 text-slate-300"
                            title="Detail model"
                          >
                            <Info className="w-3.5 h-3.5" />
                          </button>
                        )}
                        {canManageOllama && status?.online && (
                          <button
                            onClick={() => handleDeleteModel(m.name)}
                            className="p-1.5 rounded border border-red-900/60 hover:bg-red-950/60 text-red-400"
                            title="Hapus model"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>

            {modelDetails && (
              <div className="rounded-lg border border-slate-800 bg-slate-950 p-3 text-xs space-y-1">
                <div className="flex items-center justify-between">
                  <strong className="text-cyan-300 font-mono">Detail: {modelDetails.name}</strong>
                  <button onClick={() => setModelDetails(null)} className="text-slate-400 hover:text-white">
                    <X className="w-3.5 h-3.5" />
                  </button>
                </div>
                <pre className="text-[11px] text-slate-300 overflow-x-auto max-h-40 font-mono">
                  {JSON.stringify(modelDetails.data?.details || modelDetails.data?.model_info || modelDetails.data, null, 2)}
                </pre>
              </div>
            )}

            {canManageOllama && (
              <div className="border-t border-slate-800 pt-4 space-y-3">
                <p className="text-xs font-semibold text-slate-300">Unduh Model Baru (ollama pull)</p>
                <div className="flex gap-2">
                  <input
                    type="text"
                    value={pullModelName}
                    onChange={e => setPullModelName(e.target.value)}
                    placeholder="Contoh: qwen2.5:1.5b, llama3.2:1b, phi3:mini"
                    className="flex-1 rounded-md border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-emerald-500"
                  />
                  <button
                    onClick={() => handlePullModel(pullModelName)}
                    disabled={!pullModelName.trim() || Boolean(pullJob && !pullJob.completed)}
                    className="inline-flex items-center gap-1.5 rounded-md bg-cyan-600 hover:bg-cyan-500 disabled:opacity-50 px-3 py-1.5 text-xs font-medium text-white"
                  >
                    <Download className="w-3.5 h-3.5" />
                    <span>Pull Model</span>
                  </button>
                </div>

                {pullJob && (
                  <div className="rounded-lg border border-slate-800 bg-slate-950 p-3 space-y-1.5 text-xs">
                    <div className="flex items-center justify-between">
                      <span className="font-mono text-white">{pullJob.model}</span>
                      <span className="text-cyan-300">{pullJob.percent}%</span>
                    </div>
                    <div className="w-full h-1.5 rounded bg-slate-800 overflow-hidden">
                      <div
                        className={`h-full transition-all ${pullJob.error ? 'bg-red-500' : 'bg-emerald-500'}`}
                        style={{ width: `${pullJob.percent}%` }}
                      />
                    </div>
                    <p className={`text-[11px] ${pullJob.error ? 'text-red-300' : 'text-slate-400'}`}>
                      {pullJob.message}
                    </p>
                  </div>
                )}

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  {RECOMMENDED_MODELS.map(rm => (
                    <button
                      key={rm.name}
                      type="button"
                      onClick={() => handlePullModel(rm.name)}
                      disabled={Boolean(pullJob && !pullJob.completed)}
                      className="text-left rounded-lg border border-slate-800 bg-slate-950/70 hover:border-cyan-500/40 p-2.5 transition"
                    >
                      <div className="flex items-center justify-between">
                        <span className="font-mono text-xs font-semibold text-cyan-300">{rm.label}</span>
                        <Download className="w-3 h-3 text-slate-400" />
                      </div>
                      <p className="text-[11px] text-slate-400 mt-0.5">{rm.desc}</p>
                    </button>
                  ))}
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Modal: Settings & System Prompt */}
      {showSettingsModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <form
            onSubmit={handleSaveSettings}
            className="w-full max-w-lg rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-4 max-h-[88vh] overflow-y-auto"
          >
            <div className="flex items-center justify-between border-b border-slate-800 pb-3">
              <div className="flex items-center gap-2">
                <Sliders className="w-5 h-5 text-emerald-400" />
                <h3 className="font-bold text-white">Pengaturan Ollama & Chatbot</h3>
              </div>
              <button type="button" onClick={() => setShowSettingsModal(false)} className="text-slate-400 hover:text-white">
                <X className="w-5 h-5" />
              </button>
            </div>

            {canManageOllama && (
              <div className="space-y-3 border-b border-slate-800 pb-4">
                <div>
                  <label className="block text-xs font-medium text-slate-300 mb-1">URL Server Ollama</label>
                  <input
                    type="text"
                    value={settingsUrl}
                    onChange={e => setSettingsUrl(e.target.value)}
                    placeholder="http://127.0.0.1:11434"
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:outline-none focus:border-emerald-500"
                  />
                  <p className="text-[11px] text-slate-500 mt-1">
                    Default lokal: http://127.0.0.1:11434 (atau arahkan ke node GPU lain di LAN/Tailscale).
                  </p>
                </div>

                <div>
                  <label className="block text-xs font-medium text-slate-300 mb-1">Model Default</label>
                  <input
                    type="text"
                    value={settingsDefaultModel}
                    onChange={e => setSettingsDefaultModel(e.target.value)}
                    placeholder="qwen2.5:1.5b"
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:outline-none focus:border-emerald-500"
                  />
                </div>
              </div>
            )}

            <div className="space-y-3">
              <label className="inline-flex items-center gap-2 text-xs text-slate-300 cursor-pointer">
                <input
                  type="checkbox"
                  checked={includeSchema}
                  onChange={e => setIncludeSchema(e.target.checked)}
                  className="rounded border-slate-700 bg-slate-950 text-emerald-500"
                />
                <span>Sertakan konteks skema database / repository secara otomatis</span>
              </label>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-slate-300 mb-1">
                    Temperature ({temperature})
                  </label>
                  <input
                    type="range"
                    min="0"
                    max="1.5"
                    step="0.1"
                    value={temperature}
                    onChange={e => setTemperature(parseFloat(e.target.value))}
                    className="w-full"
                  />
                </div>
                <div>
                  <label className="block text-xs font-medium text-slate-300 mb-1">Context Window (num_ctx)</label>
                  <select
                    value={numCtx}
                    onChange={e => setNumCtx(parseInt(e.target.value, 10))}
                    className="w-full rounded-md border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-white"
                  >
                    <option value={2048}>2048 (Hemat RAM)</option>
                    <option value={4096}>4096 (Rekomendasi)</option>
                    <option value={8192}>8192 (Konteks Panjang)</option>
                  </select>
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1">
                  <label className="text-xs font-medium text-slate-300">System Prompt</label>
                  <div className="flex gap-1">
                    {SYSTEM_PRESETS.map(sp => (
                      <button
                        key={sp.id}
                        type="button"
                        onClick={() => setSystemPrompt(sp.prompt)}
                        className="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-[10px] text-slate-300"
                      >
                        {sp.label}
                      </button>
                    ))}
                  </div>
                </div>
                <textarea
                  rows={4}
                  value={systemPrompt}
                  onChange={e => setSystemPrompt(e.target.value)}
                  className="w-full rounded-md border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 pt-2 border-t border-slate-800">
              <button
                type="button"
                onClick={() => setShowSettingsModal(false)}
                className="px-3 py-1.5 rounded-lg border border-slate-700 text-xs text-slate-300 hover:bg-slate-800"
              >
                Tutup
              </button>
              {canManageOllama && (
                <button
                  type="submit"
                  disabled={savingSettings}
                  className="px-4 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-xs font-medium text-white"
                >
                  {savingSettings ? 'Menyimpan...' : 'Simpan Pengaturan Server'}
                </button>
              )}
            </div>
          </form>
        </div>
      )}

      {/* Modal: Context Preview (Global / DB / Repo) */}
      {showContextModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <div className="w-full max-w-2xl rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-3 max-h-[85vh] overflow-y-auto">
            <div className="flex items-center justify-between border-b border-slate-800 pb-2">
              <h3 className="font-bold text-white text-sm">
                Konteks Database & Repository yang Terhubung ke Ollama
              </h3>
              <button onClick={() => setShowContextModal(false)} className="text-slate-400 hover:text-white">
                <X className="w-4 h-4" />
              </button>
            </div>
            {contextLoading ? (
              <div className="py-8 flex items-center justify-center text-xs text-slate-400 gap-2">
                <Loader2 className="w-4 h-4 animate-spin" /> Memuat konteks database & repository...
              </div>
            ) : (
              <pre className="p-3 rounded-lg bg-slate-950 border border-slate-800 text-xs font-mono text-emerald-200 whitespace-pre-wrap">
                {contextPreviewText || '(Kosong)'}
              </pre>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
