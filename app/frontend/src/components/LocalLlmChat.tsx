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
  User as UserIcon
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

interface ConversationItem {
  id: number
  title: string
  model: string
  project_id?: number | null
  project_name?: string | null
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
  { name: 'phi3:mini', label: 'Phi-3 Mini 3.8B (~2.2 GB)', desc: 'Penalaran lebih dalam (butuh RAM >= 4 GB)' },
]

const SYSTEM_PRESETS = [
  {
    id: 'pg_assistant',
    label: 'Asisten PostgreSQL & SQL',
    prompt:
      'Kamu adalah Asisten AI Lokal (Ollama) di dashboard Postgres Manager. Jawab ringkas, jelas, dan berbahasa Indonesia. Jika membuat query PostgreSQL, gunakan sintaks yang valid, bungkus dalam blok ```sql ... ```, dan prioritaskan query SELECT yang aman.'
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
  const [conversations, setConversations] = useState<ConversationItem[]>([])
  const [activeConvId, setActiveConvId] = useState<number | null>(null)
  const [messages, setMessages] = useState<ChatMessage[]>([])

  const [selectedModel, setSelectedModel] = useState('qwen2.5:1.5b')
  const [selectedProjectId, setSelectedProjectId] = useState<string>('')
  const [includeSchema, setIncludeSchema] = useState(true)
  const [temperature, setTemperature] = useState(0.4)
  const [numCtx, setNumCtx] = useState(4096)
  const [systemPrompt, setSystemPrompt] = useState(SYSTEM_PRESETS[0].prompt)

  const [input, setInput] = useState('')
  const [streaming, setStreaming] = useState(false)
  const [errorMsg, setErrorMsg] = useState<string | null>(null)
  const abortRef = useRef<AbortController | null>(null)
  const chatBottomRef = useRef<HTMLDivElement | null>(null)

  // Modals / Drawers
  const [showModelsModal, setShowModelsModal] = useState(false)
  const [showSettingsModal, setShowSettingsModal] = useState(false)
  const [showSchemaModal, setShowSchemaModal] = useState(false)
  const [schemaPreview, setSchemaPreview] = useState<{ project: any; tables: any[]; schema_text: string } | null>(null)
  const [schemaLoading, setSchemaLoading] = useState(false)

  // Settings form
  const [settingsUrl, setSettingsUrl] = useState('http://127.0.0.1:11434')
  const [settingsDefaultModel, setSettingsDefaultModel] = useState('qwen2.5:1.5b')
  const [savingSettings, setSavingSettings] = useState(false)

  // Pull Model state
  const [pullModelName, setPullModelName] = useState('')
  const [pullJob, setPullJob] = useState<{ id: string; model: string; status: string; percent: number; message: string; completed: boolean; error?: string | null } | null>(null)
  const [modelDetails, setModelDetails] = useState<{ name: string; data: any } | null>(null)

  // SQL Execution per block key
  const [sqlResults, setSqlResults] = useState<Record<string, { loading?: boolean; error?: string; data?: SqlResult }>>({})
  const [copiedKey, setCopiedKey] = useState<string | null>(null)

  const canManageOllama = !currentUser || currentUser.is_super_admin || currentUser.role === 'admin'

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

  const loadConversations = async () => {
    try {
      const rows = await api<ConversationItem[]>('/llm/conversations')
      setConversations(rows)
    } catch {
      // ignore
    }
  }

  const loadProjects = async () => {
    try {
      const rows = await api<any[]>('/projects')
      setProjects(Array.isArray(rows) ? rows : [])
    } catch {
      // ignore
    }
  }

  useEffect(() => {
    loadStatus()
    loadConversations()
    loadProjects()
  }, [])

  useEffect(() => {
    chatBottomRef.current?.scrollIntoView({ behavior: 'smooth' })
  }, [messages, streaming])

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

  const openConversation = async (id: number) => {
    setErrorMsg(null)
    try {
      const res = await api<{ conversation: ConversationItem; messages: ChatMessage[] }>(`/llm/conversations/${id}`)
      setActiveConvId(id)
      setMessages(res.messages || [])
      if (res.conversation.model) setSelectedModel(res.conversation.model)
      setSelectedProjectId(res.conversation.project_id ? String(res.conversation.project_id) : '')
      if (res.conversation.system_prompt) setSystemPrompt(res.conversation.system_prompt)
      if (res.conversation.settings?.temperature !== undefined) setTemperature(res.conversation.settings.temperature)
      if (res.conversation.settings?.num_ctx !== undefined) setNumCtx(res.conversation.settings.num_ctx)
      if (res.conversation.settings?.include_schema !== undefined) setIncludeSchema(res.conversation.settings.include_schema)
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal membuka percakapan.')
    }
  }

  const handleNewChat = () => {
    if (streaming) return
    setActiveConvId(null)
    setMessages([])
    setSqlResults({})
    setErrorMsg(null)
  }

  const handleDeleteConversation = async (id: number, e: React.MouseEvent) => {
    e.stopPropagation()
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

  const handleInspectSchema = async () => {
    if (!selectedProjectId) return
    setShowSchemaModal(true)
    setSchemaLoading(true)
    try {
      const res = await api(`/llm/projects/${selectedProjectId}/schema`)
      setSchemaPreview(res)
    } catch (e: any) {
      setErrorMsg(e.message || 'Gagal membaca skema database.')
      setShowSchemaModal(false)
    } finally {
      setSchemaLoading(false)
    }
  }

  const handleRunSql = async (blockKey: string, sql: string) => {
    if (!selectedProjectId) {
      setSqlResults(prev => ({
        ...prev,
        [blockKey]: { error: 'Pilih proyek database di toolbar atas terlebih dahulu untuk menjalankan query.' }
      }))
      return
    }
    setSqlResults(prev => ({ ...prev, [blockKey]: { loading: true } }))
    try {
      const data = await api<SqlResult>('/llm/execute-sql', 'POST', {
        project_id: Number(selectedProjectId),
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
          message: promptText,
          model: selectedModel,
          project_id: selectedProjectId ? Number(selectedProjectId) : null,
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
          const line = chunk
            .split('\n')
            .find(l => l.startsWith('data:'))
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
              prev.map(m =>
                m.id === tempAssistantId ? { ...m, content: m.content + ev.content } : m
              )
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

      await loadConversations()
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

  const selectedProject = useMemo(
    () => projects.find(p => String(p.id) === selectedProjectId) || null,
    [projects, selectedProjectId]
  )

  const quickPrompts = useMemo(() => {
    if (selectedProject) {
      return [
        {
          title: 'Ringkasan Skema Tabel',
          prompt: `Jelaskan struktur tabel yang ada di database proyek "${selectedProject.name}" dan hubungannya.`
        },
        {
          title: 'Query Analitik Contoh',
          prompt: `Buatkan 3 query PostgreSQL SELECT yang bermanfaat untuk menganalisis data pada tabel di database "${selectedProject.name}".`
        },
        {
          title: 'Cek Optimasi & Index',
          prompt: `Berdasarkan skema database "${selectedProject.name}", kolom mana yang sebaiknya diberi INDEX untuk mempercepat query?`
        }
      ]
    }
    return [
      {
        title: 'Optimasi PostgreSQL di Pi',
        prompt: 'Berikan rekomendasi konfigurasi postgresql.conf untuk Raspberry Pi 4 RAM 4GB agar stabil dan responsif.'
      },
      {
        title: 'Contoh Skema IoT JSONB',
        prompt: 'Buatkan contoh skema tabel PostgreSQL untuk menyimpan telemetri sensor IoT menggunakan JSONB dan index GIN.'
      },
      {
        title: 'Query CTE & Window Function',
        prompt: 'Jelaskan contoh penggunaan CTE (WITH) dan Window Function (ROW_NUMBER / AVG OVER) di PostgreSQL.'
      }
    ]
  }, [selectedProject])

  const availableModels = status?.models || []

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
              Asisten AI Lokal & SQL Read-Only • Endpoint:{' '}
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
            onClick={loadStatus}
            title="Segarkan status & daftar model Ollama"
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

      {/* Main Layout: Sidebar Conversations + Chat Panel */}
      <div className="flex-1 min-h-0 grid grid-cols-1 lg:grid-cols-12 gap-4">
        {/* Left Sidebar: Conversations */}
        <div className="lg:col-span-3 rounded-xl border border-slate-800 bg-slate-900 flex flex-col min-h-0">
          <div className="p-3 border-b border-slate-800 flex items-center justify-between gap-2">
            <span className="text-xs font-semibold text-slate-300 uppercase tracking-wider">Riwayat Chat</span>
            <button
              onClick={handleNewChat}
              disabled={streaming}
              className="inline-flex items-center gap-1 rounded-md bg-emerald-600 hover:bg-emerald-500 px-2.5 py-1 text-xs font-medium text-white disabled:opacity-50"
            >
              <Plus className="w-3.5 h-3.5" />
              <span>Chat Baru</span>
            </button>
          </div>
          <div className="flex-1 overflow-y-auto p-2 space-y-1">
            {conversations.length === 0 ? (
              <div className="text-center py-8 px-3 text-xs text-slate-500">
                Belum ada riwayat percakapan. Mulai chat di sebelah kanan!
              </div>
            ) : (
              conversations.map(c => (
                <div
                  key={c.id}
                  onClick={() => openConversation(c.id)}
                  className={`group flex items-start justify-between gap-2 rounded-lg p-2.5 cursor-pointer border transition ${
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
                    <div className="flex items-center gap-1.5 mt-1 text-[10px] text-slate-400 font-mono truncate">
                      <span>{c.model}</span>
                      {c.project_name && (
                        <span className="px-1.5 py-0.2 rounded bg-cyan-950/60 text-cyan-300 border border-cyan-800/50 truncate">
                          {c.project_name}
                        </span>
                      )}
                    </div>
                  </div>
                  <button
                    onClick={e => handleDeleteConversation(c.id, e)}
                    title="Hapus percakapan"
                    className="opacity-0 group-hover:opacity-100 p-1 rounded text-slate-400 hover:text-red-400 hover:bg-red-950/40 transition"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                </div>
              ))
            )}
          </div>
        </div>

        {/* Right Area: Toolbar + Messages + Input */}
        <div className="lg:col-span-9 rounded-xl border border-slate-800 bg-slate-900 flex flex-col min-h-0">
          {/* Chat Context Toolbar */}
          <div className="p-3 border-b border-slate-800 bg-slate-900/80 flex flex-wrap items-center gap-3">
            <div className="flex items-center gap-2">
              <label className="text-[11px] text-slate-400 font-medium">Model:</label>
              <select
                value={selectedModel}
                onChange={e => setSelectedModel(e.target.value)}
                disabled={streaming}
                className="rounded-md border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs text-white focus:outline-none focus:border-emerald-500"
              >
                {availableModels.length === 0 ? (
                  <option value={selectedModel}>{selectedModel} (belum terdeteksi)</option>
                ) : (
                  availableModels.map(m => (
                    <option key={m.name} value={m.name}>
                      {m.name} ({formatBytes(m.size)})
                    </option>
                  ))
                )}
              </select>
            </div>

            <div className="flex items-center gap-2">
              <Database className="w-3.5 h-3.5 text-cyan-400" />
              <label className="text-[11px] text-slate-400 font-medium">Konteks DB:</label>
              <select
                value={selectedProjectId}
                onChange={e => setSelectedProjectId(e.target.value)}
                disabled={streaming}
                className="rounded-md border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs text-white focus:outline-none focus:border-emerald-500"
              >
                <option value="">Mode Umum (Tanpa DB)</option>
                {projects.map(p => (
                  <option key={p.id} value={String(p.id)}>
                    {p.name} ({p.db_name})
                  </option>
                ))}
              </select>
              {selectedProjectId && (
                <>
                  <label className="inline-flex items-center gap-1 text-[11px] text-slate-300 cursor-pointer">
                    <input
                      type="checkbox"
                      checked={includeSchema}
                      onChange={e => setIncludeSchema(e.target.checked)}
                      className="rounded border-slate-700 bg-slate-950 text-emerald-500"
                    />
                    <span>Sertakan Skema</span>
                  </label>
                  <button
                    type="button"
                    onClick={handleInspectSchema}
                    className="inline-flex items-center gap-1 rounded border border-slate-700 bg-slate-950 hover:bg-slate-800 px-2 py-1 text-[11px] text-cyan-300"
                  >
                    <Eye className="w-3 h-3" />
                    <span>Skema</span>
                  </button>
                </>
              )}
            </div>
          </div>

          {/* Offline Notice */}
          {!statusLoading && !status?.online && (
            <div className="mx-4 mt-3 p-3 rounded-lg border border-amber-800/70 bg-amber-950/40 text-xs text-amber-200 flex flex-wrap items-center justify-between gap-2">
              <div>
                <strong>Server Ollama belum berjalan</strong> di{' '}
                <span className="font-mono">{status?.base_url}</span>.
                {status?.local_disk_models && status.local_disk_models.length > 0 && (
                  <span className="ml-1">
                    Model terdeteksi di disk:{' '}
                    <span className="font-mono text-emerald-300">
                      {status.local_disk_models.map(m => m.name).join(', ')}
                    </span>
                    .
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
              <div className="h-full flex flex-col items-center justify-center text-center max-w-2xl mx-auto py-8">
                <div className="w-12 h-12 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-center mb-3">
                  <Sparkles className="w-6 h-6 text-emerald-400" />
                </div>
                <h3 className="text-base font-bold text-white">
                  Ngobrol dengan Local LLM ({selectedModel})
                </h3>
                <p className="text-xs text-slate-400 mt-1 max-w-md">
                  Semua inferensi berjalan lokal melalui Ollama tanpa mengirim data database Anda ke cloud eksternal.
                  {selectedProject
                    ? ` Konteks tabel proyek "${selectedProject.name}" aktif — Anda bisa langsung meminta SQL atau analisis skema.`
                    : ' Pilih proyek database di atas bila ingin AI membantu menulis & menguji query SQL secara read-only.'}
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

                        return (
                          <div key={bIdx} className="rounded-lg border border-slate-800 bg-slate-900 overflow-hidden my-2">
                            <div className="flex items-center justify-between px-3 py-1.5 bg-slate-800/70 border-b border-slate-800 text-[11px] font-mono text-slate-400">
                              <span>{b.lang || 'code'}</span>
                              <div className="flex items-center gap-2">
                                {isSql && selectedProjectId && (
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

                            {/* SQL Execution Output */}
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
                  selectedProject
                    ? `Tanyakan sesuatu atau minta query SQL untuk ${selectedProject.name}... (Enter untuk kirim, Shift+Enter baris baru)`
                    : 'Ketik pesan untuk Local LLM Ollama... (Enter untuk kirim, Shift+Enter baris baru)'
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

            {/* Installed models */}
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

            {/* Pull new model */}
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
                    Default lokal: http://127.0.0.1:11434 (atau arahkan ke node GPU lain di jaringan LAN/Tailscale).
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

      {/* Modal: Schema Preview */}
      {showSchemaModal && (
        <div className="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4">
          <div className="w-full max-w-2xl rounded-xl border border-slate-800 bg-slate-900 p-5 space-y-3 max-h-[85vh] overflow-y-auto">
            <div className="flex items-center justify-between border-b border-slate-800 pb-2">
              <h3 className="font-bold text-white text-sm">
                Konteks Skema Database yang Dikirim ke LLM
              </h3>
              <button onClick={() => setShowSchemaModal(false)} className="text-slate-400 hover:text-white">
                <X className="w-4 h-4" />
              </button>
            </div>
            {schemaLoading ? (
              <div className="py-8 flex items-center justify-center text-xs text-slate-400 gap-2">
                <Loader2 className="w-4 h-4 animate-spin" /> Membaca skema PostgreSQL...
              </div>
            ) : (
              <pre className="p-3 rounded-lg bg-slate-950 border border-slate-800 text-xs font-mono text-emerald-200 whitespace-pre-wrap">
                {schemaPreview?.schema_text || '(Kosong)'}
              </pre>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
