<template>
  <div class="space-y-4">
    <!-- Breadcrumbs -->
    <div class="flex items-center gap-1.5 text-xs text-gray-500 font-medium">
      <span>Pengaturan</span>
      <ChevronRightIcon class="w-3.5 h-3.5 text-gray-400" />
      <span class="text-gray-800">Master User</span>
    </div>

    <!-- Header Page -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-gray-950">Master User</h1>
        <p class="text-xs text-gray-500 mt-0.5">
          Kelola akun pengguna, role, dan status akun.
        </p>
      </div>

      <!-- Di layar kecil tombol selebar layar -->
      <div v-if="canCreate" class="grid grid-cols-2 gap-2 sm:flex">
        <button v-if="canCreate && canEdit"
          type="button"
          @click="showUserImport = true"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 text-xs font-medium shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span>Import</span>
        </button>
        <button v-if="canCreate"
          type="button"
          @click="openCreateModal"
          class="h-9 px-2 sm:px-3.5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-blue-600 bg-[#1D70F5] hover:bg-blue-600 text-white text-xs font-medium shadow-2xs transition cursor-pointer whitespace-nowrap"
        >
          <span>Tambah Pengguna</span>
        </button>
      </div>
    </div>

    <!-- Tab Perusahaan + Jumlah -->
    <div v-if="companyTabs.length > 1" class="inline-flex flex-wrap items-center gap-1 p-1 rounded-lg border border-gray-200 bg-gray-50 dark:border-slate-700 dark:bg-slate-800/70 text-xs">
      <button
        v-for="tab in companyTabs"
        :key="tab.key"
        type="button"
        @click="selectCompanyTab(tab.key)"
        :class="[
          'h-7 px-3 inline-flex items-center gap-1.5 rounded-md font-medium transition cursor-pointer whitespace-nowrap',
          filterCompany === tab.key
            ? 'bg-white text-gray-900 shadow-2xs border border-gray-200 dark:bg-slate-900 dark:text-white dark:border-slate-700'
            : 'text-gray-500 hover:text-gray-900 dark:text-slate-400 dark:hover:text-white'
        ]"
      >
        <span>{{ tab.label }}</span>
        <span
          :class="[
            'px-1.5 py-0.5 rounded-full text-[10px] leading-none tabular-nums',
            filterCompany === tab.key
              ? 'bg-gray-100 text-gray-700 dark:bg-slate-800 dark:text-slate-200'
              : 'bg-gray-200/70 text-gray-500 dark:bg-slate-700 dark:text-slate-400'
          ]"
        >
          {{ tab.count }}
        </span>
      </button>
    </div>

    <!-- Table Card (Clean spreadsheet aesthetic) -->
    <div class="rounded-xl border border-gray-200 bg-white shadow-xs overflow-hidden">
      <!-- Toolbar -->
      <div class="p-3 sm:px-4 border-b border-gray-200 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="text-xs text-gray-600 font-medium">
          <span>Menampilkan {{ filteredUsers.length }} dari {{ users.length }} pengguna</span>
        </div>

        <!-- Filter & Cari; di layar kecil cari di atas, filter berdampingan -->
        <div class="grid grid-cols-2 gap-2 sm:flex sm:items-center sm:flex-nowrap">
          <!-- Role Filter -->
          <div class="relative sm:min-w-[130px]">
            <select
              v-model="filterRole"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white px-3 pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
            >
              <option value="all">Semua Peran</option>
              <option value="admin">Admin</option>
              <option value="scm">SCM</option>
              <option value="ar">AR</option>
              <option value="telemarketing">Telemarketing</option>
              <option value="pajak">Pajak</option>
            </select>
            <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          </div>

          <!-- Status Filter -->
          <div class="relative sm:min-w-[150px]">
            <select
              v-model="filterStatus"
              class="h-9 w-full rounded-lg border border-gray-300 bg-white px-3 pr-8 text-xs text-gray-700 focus:outline-none focus:ring-1 focus:ring-gray-900 cursor-pointer appearance-none shadow-2xs"
            >
              <option value="all">Semua Status</option>
              <option value="active">Aktif</option>
              <option value="inactive">Nonaktif</option>
            </select>
            <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
          </div>

          <!-- Search Input -->
          <div class="relative w-full sm:w-64 col-span-2 order-first sm:order-none">
            <SearchIcon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
            <input
              type="text"
              v-model="searchQuery"
              placeholder="Cari nama, email, no. WA..."
              class="h-9 w-full rounded-lg border border-gray-300 bg-white pl-8 pr-7 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-1 focus:ring-gray-900 shadow-2xs"
            />
            <button
              v-if="searchQuery"
              type="button"
              @click="searchQuery = ''"
              class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 text-xs cursor-pointer"
            >
              <XIcon class="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </div>

      <!-- Bar Aksi Massal -->
      <div
        v-if="canEdit && selectedIds.length > 0"
        class="px-3 sm:px-4 py-2.5 border-b border-gray-200 bg-blue-50/60 dark:bg-slate-800/80 flex flex-wrap items-center justify-between gap-2 text-xs"
      >
        <div class="flex flex-wrap items-center gap-2">
          <span class="font-semibold text-gray-900 dark:text-white">{{ selectedIds.length }} pengguna dipilih</span>

          <template v-if="companyModeOptions.length > 1">
            <span class="text-gray-300 dark:text-slate-600">|</span>
            <span class="text-gray-600 dark:text-slate-300">Set akses:</span>
            <button
              v-for="opt in companyModeOptions"
              :key="`bulk-${opt.key}`"
              type="button"
              @click="handleBulkCompany(opt.slugs)"
              :disabled="isBulkProcessing"
              class="h-7 px-2.5 rounded-md border border-gray-300 bg-white hover:bg-gray-50 text-gray-800 font-medium transition cursor-pointer disabled:opacity-50"
            >
              {{ shortCompanyLabel(opt.key) }}
            </button>
          </template>

          <span class="text-gray-300 dark:text-slate-600">|</span>
          <button
            type="button"
            @click="handleBulkStatus(true)"
            :disabled="isBulkProcessing"
            class="h-7 px-2.5 rounded-md border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-medium transition cursor-pointer disabled:opacity-50"
          >
            Aktifkan / ACC
          </button>
          <button
            type="button"
            @click="handleBulkStatus(false)"
            :disabled="isBulkProcessing"
            class="h-7 px-2.5 rounded-md border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-medium transition cursor-pointer disabled:opacity-50"
          >
            Nonaktifkan
          </button>
        </div>

        <button
          type="button"
          @click="selectedIds = []"
          :disabled="isBulkProcessing"
          class="h-7 px-2.5 rounded-md border border-gray-300 bg-white hover:bg-gray-50 text-gray-600 font-medium transition cursor-pointer disabled:opacity-50"
        >
          Batal
        </button>
      </div>

      <!-- Layar kecil: satu kartu per pengguna -->
      <div class="md:hidden">
        <div v-if="isLoading" class="py-8 text-center text-xs text-gray-500">Memuat data...</div>
        <div v-else-if="filteredUsers.length === 0" class="py-8 text-center text-xs text-gray-500">Tidak ada data pengguna.</div>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="user in filteredUsers" :key="user.id" class="p-4 space-y-2 text-xs text-gray-700">
            <div class="flex items-start justify-between gap-3">
              <div class="flex items-start gap-2.5 min-w-0">
                <input
                  v-if="canEdit"
                  type="checkbox"
                  :checked="selectedIds.includes(user.id)"
                  :disabled="!canManageUser(user)"
                  @change="toggleSelectUser(user.id)"
                  class="mt-0.5 rounded border-gray-300 text-gray-900 focus:ring-gray-900 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                />
                <div class="min-w-0">
                  <p class="text-sm font-medium text-gray-900 break-words">
                    {{ user.name }}<span v-if="currentUser?.id === user.id" class="text-gray-400 font-normal ml-1">(Anda)</span>
                  </p>
                  <p class="mt-0.5 text-gray-500 break-words">{{ user.email || '-' }}</p>
                </div>
              </div>
              <button
                v-if="canEdit"
                type="button"
                @click="handleToggleStatus(user)"
                :disabled="currentUser?.id === user.id && user.is_active"
                class="inline-flex items-center gap-1.5 shrink-0 font-medium cursor-pointer disabled:cursor-not-allowed"
                :class="user.is_active ? 'text-gray-900' : 'text-amber-700'"
                :title="user.is_active ? 'Klik untuk nonaktifkan' : 'Klik untuk aktifkan'"
              >
                <span class="w-1.5 h-1.5 rounded-full" :class="user.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                {{ user.is_active ? 'Aktif' : 'Nonaktif' }}
              </button>
              <span
                v-else
                class="inline-flex items-center gap-1.5 shrink-0 font-medium"
                :class="user.is_active ? 'text-gray-900' : 'text-gray-500'"
              >
                <span class="w-1.5 h-1.5 rounded-full" :class="user.is_active ? 'bg-emerald-500' : 'bg-gray-400'"></span>
                {{ user.is_active ? 'Aktif' : 'Nonaktif' }}
              </span>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex flex-wrap items-center gap-2 min-w-0 text-gray-500">
                <span class="inline-flex items-center gap-1">
                  <span>{{ formatRole(user.role) }}</span>
                  <span
                    v-if="isUserCustomPermission(user)"
                    class="px-1.5 py-0.5 rounded text-[10px] leading-none font-medium bg-blue-50 text-blue-700 border border-blue-200 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30"
                  >
                    Custom
                  </span>
                </span>
                <span>·</span>
                <select
                  v-if="canEdit && canManageUser(user) && companyModeOptions.length > 1"
                  :value="companyModeKeyFor(user)"
                  :disabled="updatingCompanyUserId === user.id"
                  @change="handleQuickCompanyChange(user, $event.target.value)"
                  :class="['h-6 px-2 rounded-full border text-[11px] font-medium cursor-pointer focus:outline-none disabled:opacity-50', companyBadgeClass(companyModeKeyFor(user))]"
                >
                  <option v-for="opt in companyModeOptions" :key="opt.key" :value="opt.key">{{ shortCompanyLabel(opt.key) }}</option>
                </select>
                <span v-else :class="['inline-flex items-center h-6 px-2 rounded-full border text-[11px] font-medium', companyBadgeClass(companyModeKeyFor(user))]">
                  {{ shortCompanyLabel(companyModeKeyFor(user)) }}
                </span>
                <span>·</span>
                <span>{{ user.whatsapp ? `+${user.whatsapp}` : '-' }}</span>
              </div>
              <div v-if="canEdit || canDelete" class="flex items-center gap-1.5 shrink-0">
                <button
                  v-if="!user.is_active"
                  type="button"
                  @click="handleApproveUser(user)"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-gray-700 font-medium cursor-pointer"
                >
                  ACC
                </button>
                <button v-if="canEdit"
                  type="button"
                  @click="openEditModal(user)"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-gray-700 font-medium cursor-pointer"
                >
                  Edit
                </button>
                <button v-if="canDelete"
                  type="button"
                  @click="confirmDeleteUser(user)"
                  :disabled="currentUser?.id === user.id"
                  class="h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-red-600 font-medium cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  Hapus
                </button>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Clean Ordinary Table -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-xs text-gray-900 border-collapse">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 text-gray-700 font-semibold whitespace-nowrap">
              <th v-if="canEdit" scope="col" class="py-2.5 px-3 text-center w-10 border-r border-gray-200">
                <input
                  type="checkbox"
                  :checked="isAllSelected"
                  :disabled="manageableFilteredUsers.length === 0"
                  @change="toggleSelectAll"
                  title="Pilih semua pengguna yang tampil"
                  class="rounded border-gray-300 text-gray-900 focus:ring-gray-900 cursor-pointer disabled:opacity-40"
                />
              </th>
              <th scope="col" class="py-2.5 px-3 text-center w-12 border-r border-gray-200">No</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Nama</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Email</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Peran</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">Perusahaan</th>
              <th scope="col" class="py-2.5 px-3 border-r border-gray-200">No. WhatsApp</th>
              <th scope="col" class="py-2.5 px-3 text-center border-r border-gray-200">Status</th>
              <th v-if="canEdit || canDelete" scope="col" class="py-2.5 px-3 text-center w-28">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="isLoading" class="text-center">
              <td :colspan="tableColspan" class="py-10 text-gray-500">
                <RefreshCwIcon class="w-4 h-4 animate-spin mx-auto mb-1 text-gray-400" />
                <span>Memuat data...</span>
              </td>
            </tr>

            <tr v-else-if="filteredUsers.length === 0" class="text-center">
              <td :colspan="tableColspan" class="py-10 text-gray-500">
                <span>Tidak ada data pengguna.</span>
              </td>
            </tr>

            <tr
              v-else
              v-for="(user, idx) in filteredUsers"
              :key="user.id"
              class="hover:bg-gray-50/70 text-gray-800"
            >
              <!-- Checkbox -->
              <td v-if="canEdit" class="py-2.5 px-3 text-center border-r border-gray-100">
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(user.id)"
                  :disabled="!canManageUser(user)"
                  @change="toggleSelectUser(user.id)"
                  class="rounded border-gray-300 text-gray-900 focus:ring-gray-900 cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed"
                />
              </td>

              <!-- 1. No -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-600">
                {{ idx + 1 }}
              </td>

              <!-- 2. Nama -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap font-medium text-gray-950">
                <span>{{ user.name }}</span>
                <span v-if="currentUser?.id === user.id" class="text-gray-400 font-normal ml-1">(Anda)</span>
              </td>

              <!-- 3. Email -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                {{ user.email || '-' }}
              </td>

              <!-- 4. Peran -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span>{{ formatRole(user.role) }}</span>
                <span
                  v-if="isUserCustomPermission(user)"
                  class="ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] leading-none font-medium bg-blue-50 text-blue-700 border border-blue-200 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30"
                >
                  Custom
                </span>
              </td>

              <!-- 5. Akses Perusahaan (1 klik ubah langsung bila punya akses multi-perusahaan) -->
              <td class="py-2 px-3 border-r border-gray-100 whitespace-nowrap">
                <select
                  v-if="canEdit && canManageUser(user) && companyModeOptions.length > 1"
                  :value="companyModeKeyFor(user)"
                  :disabled="updatingCompanyUserId === user.id"
                  @change="handleQuickCompanyChange(user, $event.target.value)"
                  title="Klik untuk ubah akses perusahaan"
                  :class="['h-6.5 px-2 pr-5 rounded-full border text-[11px] font-medium cursor-pointer focus:outline-none focus:ring-1 focus:ring-gray-900 disabled:opacity-50', companyBadgeClass(companyModeKeyFor(user))]"
                >
                  <option v-for="opt in companyModeOptions" :key="opt.key" :value="opt.key">{{ shortCompanyLabel(opt.key) }}</option>
                </select>
                <span
                  v-else
                  :class="['inline-flex items-center h-6.5 px-2.5 rounded-full border text-[11px] font-medium', companyBadgeClass(companyModeKeyFor(user))]"
                >
                  {{ shortCompanyLabel(companyModeKeyFor(user)) }}
                </span>
              </td>

              <!-- 6. No. WhatsApp -->
              <td class="py-2.5 px-3 border-r border-gray-100 whitespace-nowrap text-gray-700">
                <span v-if="user.whatsapp">+{{ user.whatsapp }}</span>
                <span v-else class="text-gray-400">-</span>
              </td>

              <!-- 7. Status -->
              <td class="py-2.5 px-3 text-center border-r border-gray-100 whitespace-nowrap text-gray-700">
                <button
                  v-if="canEdit"
                  type="button"
                  @click="handleToggleStatus(user)"
                  :disabled="currentUser?.id === user.id && user.is_active"
                  class="cursor-pointer text-xs transition disabled:cursor-not-allowed hover:underline"
                  :class="user.is_active ? 'text-gray-900 font-medium' : 'text-gray-500 font-medium'"
                  :title="user.is_active ? 'Klik untuk nonaktifkan' : 'Klik untuk aktifkan'"
                >
                  {{ user.is_active ? 'Aktif' : 'Nonaktif' }}
                </button>
                <span v-else class="text-xs font-medium" :class="user.is_active ? 'text-gray-900' : 'text-gray-500'">
                  {{ user.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>

              <!-- 8. Aksi -->
              <td v-if="canEdit || canDelete" class="py-2.5 px-3 text-center whitespace-nowrap text-gray-700">
                <div class="inline-flex items-center justify-center gap-1">
                  <!-- Tombol ACC / Setujui (Hanya untuk akun nonaktif / pending) -->
                  <button
                    v-if="!user.is_active"
                    type="button"
                    @click="handleApproveUser(user)"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-emerald-600 hover:text-emerald-800 hover:bg-emerald-50 transition cursor-pointer"
                    title="Setujui (ACC) Pengguna"
                  >
                    <CheckIcon class="w-3.5 h-3.5" />
                  </button>

                  <!-- Tombol Edit -->
                  <button v-if="canEdit"
                    type="button"
                    @click="openEditModal(user)"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-500 hover:text-gray-900 hover:bg-gray-100 transition cursor-pointer"
                    title="Edit Pengguna"
                  >
                    <PencilIcon class="w-3.5 h-3.5" />
                  </button>

                  <!-- Tombol Hapus -->
                  <button v-if="canDelete"
                    type="button"
                    @click="confirmDeleteUser(user)"
                    :disabled="currentUser?.id === user.id"
                    class="h-7 w-7 inline-flex items-center justify-center rounded-md text-gray-400 hover:text-red-600 hover:bg-red-50 transition cursor-pointer disabled:opacity-20 disabled:cursor-not-allowed"
                    title="Hapus Pengguna"
                  >
                    <Trash2Icon class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ================= MODAL TAMBAH / EDIT USER ================= -->
    <div
      v-if="isModalOpen"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs"
    >
      <div
        :class="[
          'bg-white rounded-xl w-full shadow-lg border border-gray-200 max-h-[90vh] flex flex-col overflow-hidden',
          showUserPermissionsEditor ? 'max-w-2xl' : 'max-w-lg',
        ]"
      >
        <!-- Header Modal -->
        <div class="flex items-center justify-between border-b border-gray-200 px-5 py-3.5 shrink-0">
          <h3 class="text-sm font-bold text-gray-950">
            {{ isEditMode ? 'Edit Pengguna' : 'Tambah Pengguna' }}
          </h3>
          <button
            type="button"
            @click="isModalOpen = false"
            class="text-gray-400 hover:text-gray-600 cursor-pointer"
          >
            <XIcon class="w-4 h-4" />
          </button>
        </div>

        <!-- Form Body -->
        <form @submit.prevent="submitUserForm" class="flex flex-col min-h-0 flex-1 text-xs">
          <div class="overflow-y-auto px-5 py-3.5 space-y-3">
          <div v-if="formError" class="p-2 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">
            {{ formError }}
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <!-- Nama Lengkap -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">Nama Lengkap</label>
              <input
                v-model="userForm.name"
                type="text"
                required
                placeholder="Nama pengguna"
                class="w-full h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-xs focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>

            <!-- Email -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">Email <span class="font-normal text-gray-400">(opsional)</span></label>
              <input
                v-model="userForm.email"
                type="email"
                placeholder="email@perusahaan.com"
                class="w-full h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-xs focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <!-- Nomor WhatsApp -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">No. WhatsApp</label>
              <input
                v-model="userForm.whatsapp"
                type="text"
                placeholder="08xxxxxxxxxx"
                class="w-full h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-xs focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>

            <!-- Pilihan Role -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">Peran (Role)</label>
              <div class="relative">
                <select
                  v-model="userForm.role"
                  @change="handleRoleChange"
                  required
                  class="w-full h-8 px-2.5 pr-7 rounded-lg border border-gray-300 bg-white text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 appearance-none cursor-pointer"
                >
                  <option value="admin">Admin</option>
                  <option value="scm">SCM</option>
                  <option value="ar">AR</option>
                  <option value="telemarketing">Telemarketing</option>
                  <option value="pajak">Pajak</option>
                </select>
                <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <!-- Akses Perusahaan -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">Akses Perusahaan</label>
              <div class="relative">
                <select
                  v-model="selectedCompanyMode"
                  :disabled="companyModeOptions.length <= 1"
                  required
                  class="w-full h-8 px-2.5 pr-7 rounded-lg border border-gray-300 bg-white text-xs text-gray-800 focus:outline-none focus:ring-1 focus:ring-gray-900 appearance-none cursor-pointer disabled:bg-gray-50 disabled:text-gray-500 disabled:cursor-not-allowed"
                >
                  <option v-for="opt in companyModeOptions" :key="opt.key" :value="opt.key">
                    {{ opt.label }}
                  </option>
                </select>
                <ChevronDownIcon class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" />
              </div>
            </div>

            <!-- Password -->
            <div>
              <label class="block font-medium text-gray-700 mb-1">
                Password {{ isEditMode ? '(Opsional)' : '' }}
              </label>
              <input
                v-model="userForm.password"
                type="password"
                :required="!isEditMode"
                placeholder="Min. 8 karakter, huruf &amp; angka"
                class="w-full h-8 px-2.5 rounded-lg border border-gray-300 bg-white text-xs focus:outline-none focus:ring-1 focus:ring-gray-900"
              />
            </div>
          </div>

          <!-- Status Aktif / Nonaktif -->
          <div class="pt-0.5 flex items-center gap-2">
            <input
              id="isActiveCheck"
              type="checkbox"
              v-model="userForm.is_active"
              class="rounded border-gray-300 text-gray-900 focus:ring-gray-900 cursor-pointer"
            />
            <label for="isActiveCheck" class="text-xs text-gray-700 font-medium cursor-pointer select-none">
              {{ userForm.is_active ? 'Status: Aktif' : 'Status: Nonaktif' }}
            </label>
          </div>

          <!-- Hak Akses Per User (Khusus CV TOP SELULAR) -->
          <div v-if="isCvTop && (userForm.company_slugs || []).includes('top')" class="pt-1 space-y-1.5">
            <p v-if="userForm.role === 'admin'" class="text-[11px] text-gray-500">
              Role Admin selalu mengikuti hak akses penuh dari menu Role Permission.
            </p>
            <template v-else>
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                  <label class="font-medium text-gray-700">Hak Akses Modul</label>
                  <span
                    :class="[
                      'px-1.5 py-0.5 rounded text-[10px] leading-none font-medium border',
                      userForm.has_custom_permissions
                        ? 'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30'
                        : 'bg-gray-100 text-gray-600 border-gray-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700',
                    ]"
                  >
                    {{ userForm.has_custom_permissions ? 'Khusus user ini' : 'Default peran' }}
                  </span>
                </div>
                <button
                  v-if="userForm.has_custom_permissions"
                  type="button"
                  @click="resetUserPermissionsToRoleDefault"
                  class="text-[11px] font-medium text-blue-600 hover:underline dark:text-blue-400 cursor-pointer"
                >
                  Reset ke default peran
                </button>
              </div>

              <div class="rounded-lg border border-gray-200 bg-white overflow-x-auto">
                <table class="w-full min-w-[420px] table-fixed text-xs">
                  <thead class="border-b border-gray-200 bg-gray-50 text-gray-500">
                    <tr>
                      <th class="w-[44%] px-2.5 py-2 text-left font-medium">Modul</th>
                      <th class="px-1.5 py-2 font-medium text-center">Lihat</th>
                      <th class="px-1.5 py-2 font-medium text-center">Tambah</th>
                      <th class="px-1.5 py-2 font-medium text-center">Edit</th>
                      <th class="px-1.5 py-2 font-medium text-center">Hapus</th>
                    </tr>
                  </thead>
                  <tbody>
                    <template v-for="group in permissionGroups" :key="group.label">
                      <tr class="border-b border-gray-100 bg-gray-50/50">
                        <th colspan="5" class="px-2.5 py-1.5 text-left text-[10px] font-medium uppercase tracking-wider text-gray-400">
                          {{ group.label }}
                        </th>
                      </tr>
                      <tr
                        v-for="mod in group.modules"
                        :key="mod.key"
                        class="border-b border-gray-100 last:border-0 hover:bg-gray-50/50"
                      >
                        <td class="px-2.5 py-1.5 text-gray-700">{{ mod.label }}</td>
                        <td v-for="action in permissionActions" :key="action.key" class="px-1.5 py-1.5 text-center">
                          <input
                            v-if="action.key === 'view' || mod.transaction || mod.key.startsWith('master_')"
                            type="checkbox"
                            :checked="hasFormPermission(mod.key, action.key)"
                            :disabled="action.key !== 'view' && !hasFormPermission(mod.key, 'view')"
                            @change="setFormPermission(mod.key, action.key, $event.target.checked)"
                            :aria-label="action.label + ' ' + mod.label"
                            class="size-3.5 rounded border-gray-300 accent-blue-600 focus:ring-blue-500 cursor-pointer disabled:cursor-not-allowed disabled:opacity-40"
                          />
                          <span v-else class="text-gray-300" aria-label="Tidak tersedia">—</span>
                        </td>
                      </tr>
                    </template>
                  </tbody>
                </table>
              </div>

              <p class="text-[11px] text-gray-500">
                Acuan awal mengikuti Role Permission. Ubah centang bila ingin mengatur akses khusus user ini.
              </p>
            </template>
          </div>
          </div>

          <!-- Actions Button -->
          <div class="px-5 py-3 flex items-center justify-end gap-2 border-t border-gray-100 shrink-0 bg-white">
            <button
              type="button"
              @click="isModalOpen = false"
              class="h-8 px-3 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 text-xs font-medium cursor-pointer"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="isSaving"
              class="h-8 px-4 rounded-lg bg-[#1D70F5] hover:bg-blue-600 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
            >
              <span>{{ isSaving ? 'Menyimpan...' : 'Simpan' }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- ================= MODAL KONFIRMASI HAPUS ================= -->
    <div
      v-if="userToDelete"
      class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-xs"
    >
      <div class="bg-white rounded-xl max-w-sm w-full p-5 shadow-lg border border-gray-200 space-y-3">
        <h3 class="text-sm font-bold text-gray-950">Hapus Pengguna</h3>
        <p class="text-xs text-gray-600">
          Hapus pengguna <strong class="text-gray-900">{{ userToDelete.name }}</strong><template v-if="userToDelete.email"> ({{ userToDelete.email }})</template>?
        </p>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button v-if="canDelete"
            type="button"
            @click="userToDelete = null"
            class="h-8 px-3 rounded-lg border border-gray-300 hover:bg-gray-50 text-xs font-medium text-gray-700 cursor-pointer"
          >
            Batal
          </button>
          <button v-if="canDelete"
            type="button"
            @click="executeDeleteUser"
            :disabled="isDeleting"
            class="h-8 px-3 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-medium cursor-pointer disabled:opacity-50"
          >
            <span>{{ isDeleting ? 'Menghapus...' : 'Hapus' }}</span>
          </button>
        </div>
      </div>
    </div>

    <UserImportModal
      :is-open="showUserImport"
      :can-create-admin="currentUser?.role === 'admin'"
      :available-companies="availableCompanies"
      @close="showUserImport = false"
      @imported="fetchUsers({ silent: true })"
    />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import axios from 'axios';
import { notify } from '@/composables/useNotify';
import { useAuth } from '@/composables/useAuth';
import { companySlug } from '@/composables/useCompany';
import { useAutoRefresh } from '@/composables/useAutoRefresh';
import UserImportModal from '@/components/UserImportModal.vue';
import {
  ChevronRightIcon,
  ChevronDownIcon,
  SearchIcon,
  XIcon,
  RefreshCwIcon,
  Check as CheckIcon,
  Pencil as PencilIcon,
  Trash2 as Trash2Icon,
} from 'lucide-vue-next';

const { user: currentUser, canEdit, canCreate, canDelete, checkAuth } = useAuth();
const isCvTop = companySlug === 'top';

const permissionActions = [
  { key: 'view', label: 'Lihat' },
  { key: 'create', label: 'Tambah' },
  { key: 'edit', label: 'Edit' },
  { key: 'delete', label: 'Hapus' },
];

const permissionGroups = [
  {
    label: 'Transaksi',
    modules: [
      { key: 'drafts', label: 'Draft', transaction: true },
      { key: 'invoices', label: 'Invoice', transaction: true },
      { key: 'data_program', label: 'Data Program', transaction: true },
      { key: 'form_program', label: 'Form Program', transaction: true },
    ],
  },
  {
    label: 'Riwayat',
    modules: [
      { key: 'riwayat_program', label: 'Riwayat Program & Approval' },
      { key: 'email_logs', label: 'Riwayat Email' },
    ],
  },
  {
    label: 'Master Data',
    modules: [
      { key: 'master_program', label: 'Master Program' },
      { key: 'master_dealer', label: 'Master Dealer' },
      { key: 'master_customer', label: 'Master Badan Usaha' },
      { key: 'master_user', label: 'Master User' },
    ],
  },
];

// Daftar hak akses & bawaan per peran; diganti dengan daftar dari server (User::AVAILABLE_PERMISSIONS) saat data dimuat
const permissionList = ref({
  drafts: 'Draft',
  invoices: 'Invoice',
  form_program: 'Form Program',
  data_program: 'Data Program',
  riwayat_program: 'Riwayat Program & Approval',
  email_logs: 'Riwayat Email',
  master_program: 'Master Program',
  master_dealer: 'Master Dealer',
  master_customer: 'Master Badan Usaha',
  master_user: 'Master User',
});

const ALL_MODULES = ['drafts', 'invoices', 'form_program', 'data_program', 'riwayat_program', 'email_logs', 'master_program', 'master_dealer', 'master_customer', 'master_user'];
const roleDefaults = ref({
  admin: ALL_MODULES,
  scm: ALL_MODULES,
  ar: ['drafts', 'invoices', 'riwayat_program'],
  telemarketing: ['form_program', 'riwayat_program'],
  pajak: ['data_program', 'invoices', 'riwayat_program'],
});

// State
const DEFAULT_COMPANIES = [
  { slug: 'top', name: 'CV TOP SELULAR' },
  { slug: 'msi', name: 'PT MEDIA SELULAR INDONESIA' },
];
const COMPANY_NAMES = {
  top: 'CV TOP SELULAR',
  msi: 'PT MEDIA SELULAR INDONESIA',
};

const users = ref([]);
const availableCompanies = ref([...DEFAULT_COMPANIES]);
const isLoading = ref(false);
const searchQuery = ref('');
const filterCompany = ref('all');
const filterRole = ref('all');
const filterStatus = ref('all');
const selectedIds = ref([]);
const updatingCompanyUserId = ref(null);
const isBulkProcessing = ref(false);

const tableColspan = computed(() => {
  let cols = 7;
  if (canEdit.value) cols += 1;
  if (canEdit.value || canDelete.value) cols += 1;
  return cols;
});

// Modal Form State
const isModalOpen = ref(false);
const isEditMode = ref(false);
const isSaving = ref(false);
const formError = ref('');
const userForm = ref({
  id: null,
  name: '',
  email: '',
  whatsapp: '',
  role: 'scm',
  has_custom_permissions: false,
  permissions: [],
  company_slugs: [companySlug],
  password: '',
  is_active: true,
});

const showUserPermissionsEditor = computed(() =>
  isCvTop && userForm.value.role !== 'admin' && (userForm.value.company_slugs || []).includes('top')
);

const isUserCustomPermission = (user) =>
  isCvTop && Boolean(user?.has_custom_permissions) && user?.role !== 'admin' && userCompanySlugs(user).includes('top');

const formPermissionKey = (module, action) => (action === 'view' ? module : `${module}_${action}`);

const hasFormPermission = (module, action) =>
  userForm.value.permissions.includes(formPermissionKey(module, action));

const setFormPermission = (module, action, enabled) => {
  const next = new Set(userForm.value.permissions);
  const key = formPermissionKey(module, action);
  if (enabled) {
    next.add(key);
  } else {
    next.delete(key);
    if (action === 'view') {
      next.delete(`${module}_create`);
      next.delete(`${module}_edit`);
      next.delete(`${module}_delete`);
    }
  }
  userForm.value.permissions = [...next];
  userForm.value.has_custom_permissions = true;
};

const resetUserPermissionsToRoleDefault = () => {
  const defaults = roleDefaults.value[userForm.value.role] || [];
  userForm.value.permissions = [...defaults];
  userForm.value.has_custom_permissions = false;
};

// Delete Modal State
const userToDelete = ref(null);
const isDeleting = ref(false);

const companyModeOptions = computed(() => {
  const list = availableCompanies.value.length ? availableCompanies.value : DEFAULT_COMPANIES;
  if (list.length <= 1) {
    return list.map((c) => ({ key: c.slug, label: c.name, slugs: [c.slug] }));
  }
  return [
    ...list.map((c) => ({ key: c.slug, label: c.name, slugs: [c.slug] })),
    { key: 'both', label: 'CV TOP & PT MSI', slugs: list.map((c) => c.slug) },
  ];
});

const selectedCompanyMode = computed({
  get() {
    const current = userForm.value.company_slugs || [];
    const matched = companyModeOptions.value.find(
      (opt) => opt.slugs.length === current.length && opt.slugs.every((s) => current.includes(s))
    );
    return matched ? matched.key : (companyModeOptions.value[0]?.key || 'top');
  },
  set(modeKey) {
    const matched = companyModeOptions.value.find((opt) => opt.key === modeKey);
    if (matched) {
      userForm.value.company_slugs = [...matched.slugs];
    }
  },
});

const userCompanySlugs = (user) => {
  if (Array.isArray(user.company_slugs) && user.company_slugs.length) {
    return user.company_slugs;
  }
  if (Array.isArray(user.accessible_companies) && user.accessible_companies.length) {
    return user.accessible_companies;
  }
  return user.role === 'admin' ? ['top', 'msi'] : ['top'];
};

const formatCompanies = (user) => {
  const slugs = userCompanySlugs(user);
  if (slugs.length > 1) return 'CV TOP & PT MSI';
  return COMPANY_NAMES[slugs[0]] || slugs[0] || '-';
};

const SHORT_COMPANY_LABELS = {
  top: 'CV TOP',
  msi: 'PT MSI',
  both: 'TOP & MSI',
};

const shortCompanyLabel = (key) => SHORT_COMPANY_LABELS[key] || COMPANY_NAMES[key] || key || '-';

const companyModeKeyFor = (user) => {
  const slugs = userCompanySlugs(user);
  if (slugs.length > 1) return 'both';
  return slugs[0] || 'top';
};

const companyBadgeClass = (modeKey) => ({
  both: 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-300 dark:border-emerald-500/30',
  msi: 'bg-sky-50 text-sky-700 border-sky-200 dark:bg-sky-500/15 dark:text-sky-300 dark:border-sky-500/30',
  top: 'bg-gray-100 text-gray-700 border-gray-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700',
}[modeKey] || 'bg-gray-100 text-gray-700 border-gray-200');

const companyTabs = computed(() => {
  const list = availableCompanies.value.length ? availableCompanies.value : [];
  if (list.length <= 1) return [];
  const tabs = [
    { key: 'all', label: 'Semua', count: users.value.length },
    ...list.map((c) => ({
      key: c.slug,
      label: shortCompanyLabel(c.slug),
      count: users.value.filter((u) => userCompanySlugs(u).includes(c.slug)).length,
    })),
    {
      key: 'both',
      label: shortCompanyLabel('both'),
      count: users.value.filter((u) => userCompanySlugs(u).length > 1).length,
    },
  ];
  return tabs;
});

const selectCompanyTab = (key) => {
  filterCompany.value = key;
  selectedIds.value = [];
};

const canManageUser = (user) => {
  if (!canEdit.value || !user) return false;
  if (user.role === 'admin' && currentUser.value?.role !== 'admin') return false;
  return true;
};

// Filtered Users Computed
const filteredUsers = computed(() => {
  return users.value.filter((u) => {
    if (filterCompany.value !== 'all') {
      const slugs = userCompanySlugs(u);
      if (filterCompany.value === 'both') {
        if (slugs.length < 2) return false;
      } else if (!slugs.includes(filterCompany.value)) {
        return false;
      }
    }
    if (filterRole.value !== 'all' && u.role !== filterRole.value) {
      return false;
    }
    if (filterStatus.value === 'active' && !u.is_active) {
      return false;
    }
    if (filterStatus.value === 'inactive' && u.is_active) {
      return false;
    }
    if (searchQuery.value) {
      const q = searchQuery.value.toLowerCase();
      const matchName = (u.name || '').toLowerCase().includes(q);
      const matchEmail = (u.email || '').toLowerCase().includes(q);
      const matchWa = (u.whatsapp || '').includes(q);
      return matchName || matchEmail || matchWa;
    }
    return true;
  });
});

const manageableFilteredUsers = computed(() => filteredUsers.value.filter(canManageUser));

const isAllSelected = computed(() =>
  manageableFilteredUsers.value.length > 0
  && manageableFilteredUsers.value.every((u) => selectedIds.value.includes(u.id))
);

const toggleSelectAll = () => {
  if (isAllSelected.value) {
    selectedIds.value = [];
  } else {
    selectedIds.value = manageableFilteredUsers.value.map((u) => u.id);
  }
};

const toggleSelectUser = (id) => {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter((item) => item !== id);
  } else {
    selectedIds.value = [...selectedIds.value, id];
  }
};

const areAllPermissionsChecked = computed(() => {
  const allKeys = Object.keys(permissionList.value);
  return allKeys.every((k) => userForm.value.permissions.includes(k));
});

const toggleAllPermissions = () => {
  if (areAllPermissionsChecked.value) {
    userForm.value.permissions = [];
  } else {
    userForm.value.permissions = Object.keys(permissionList.value);
  }
};

const handleRoleChange = () => {
  const defaults = roleDefaults.value[userForm.value.role];
  if (defaults) {
    userForm.value.permissions = [...defaults];
  }
  userForm.value.has_custom_permissions = false;
  if (!isEditMode.value && userForm.value.role === 'admin') {
    const allSlugs = (availableCompanies.value || []).map((c) => c.slug);
    if (allSlugs.length) {
      userForm.value.company_slugs = allSlugs;
    }
  }
};

// Fetch Data
const fetchUsers = async ({ silent = false } = {}) => {
  if (!silent) isLoading.value = true;
  try {
    const res = await axios.get('/api/users');
    if (res.data?.success) {
      users.value = res.data.data || [];
      const validIds = new Set(users.value.map((u) => u.id));
      selectedIds.value = selectedIds.value.filter((id) => validIds.has(id));
      if (Array.isArray(res.data.companies) && res.data.companies.length) {
        availableCompanies.value = res.data.companies;
      }
      if (res.data.available_permissions) permissionList.value = res.data.available_permissions;
      if (res.data.default_permissions) roleDefaults.value = { ...roleDefaults.value, ...res.data.default_permissions };
    }
  } catch (err) {
    console.error('Gagal memuat master user:', err);
  } finally {
    if (!silent) isLoading.value = false;
  }
};

onMounted(() => {
  fetchUsers();
});

// Import akun dari Excel (nama, No WA, email, peran & perusahaan)
const showUserImport = ref(false);

useAutoRefresh(() => fetchUsers({ silent: true }), {
  isPaused: () => isLoading.value || isModalOpen.value || userToDelete.value !== null || isSaving.value || isDeleting.value
    || showUserImport.value || updatingCompanyUserId.value !== null || isBulkProcessing.value,
});

// Modal Actions
const openCreateModal = () => {
  if (!canCreate.value) return;
  isEditMode.value = false;
  formError.value = '';
  const allowedSlugs = availableCompanies.value.map((c) => c.slug);
  const defaultSlugs = allowedSlugs.includes(companySlug)
    ? [companySlug]
    : [allowedSlugs[0] || 'top'];

  userForm.value = {
    id: null,
    name: '',
    email: '',
    whatsapp: '',
    role: 'scm',
    has_custom_permissions: false,
    permissions: [...(roleDefaults.value.scm || [])],
    company_slugs: defaultSlugs,
    password: '',
    is_active: true,
  };
  isModalOpen.value = true;
};

const openEditModal = (user) => {
  if (!canEdit.value) return;
  isEditMode.value = true;
  formError.value = '';

  const isCustom = isUserCustomPermission(user);
  let perms = [];
  if (isCustom && Array.isArray(user.permissions)) {
    perms = [...user.permissions];
  } else if (roleDefaults.value[user.role]) {
    perms = [...roleDefaults.value[user.role]];
  } else if (Array.isArray(user.effective_permissions)) {
    perms = [...user.effective_permissions];
  }

  userForm.value = {
    id: user.id,
    name: user.name || '',
    email: user.email || '',
    whatsapp: user.whatsapp || '',
    role: user.role || 'scm',
    has_custom_permissions: isCustom,
    permissions: perms,
    company_slugs: [...userCompanySlugs(user)],
    password: '',
    is_active: Boolean(user.is_active),
  };
  isModalOpen.value = true;
};

const submitUserForm = async () => {
  if (!(isEditMode.value ? canEdit.value : canCreate.value)) return;
  isSaving.value = true;
  formError.value = '';
  try {
    const { permissions, has_custom_permissions, ...payload } = userForm.value;
    if (showUserPermissionsEditor.value) {
      payload.has_custom_permissions = Boolean(has_custom_permissions);
      if (payload.has_custom_permissions) {
        payload.permissions = [...permissions];
      }
    }
    if (isEditMode.value) {
      await axios.put(`/api/users/${userForm.value.id}`, payload);
      if (userForm.value.id === currentUser.value?.id) {
        await checkAuth();
      }
    } else {
      await axios.post('/api/users', payload);
    }
    isModalOpen.value = false;
    await fetchUsers();
  } catch (err) {
    const msg = err.response?.data?.message || err.response?.data?.error || 'Gagal menyimpan data pengguna.';
    formError.value = msg;
  } finally {
    isSaving.value = false;
  }
};

const handleQuickCompanyChange = async (user, modeKey) => {
  const opt = companyModeOptions.value.find((item) => item.key === modeKey);
  if (!opt || updatingCompanyUserId.value === user.id) return;

  updatingCompanyUserId.value = user.id;
  try {
    const res = await axios.patch(`/api/users/${user.id}/companies`, {
      company_slugs: opt.slugs,
    });
    if (res.data?.success) {
      user.company_slugs = res.data.data?.company_slugs || [...opt.slugs];
      user.accessible_companies = res.data.data?.accessible_companies || [...opt.slugs];
      notify.success(res.data.message || 'Akses perusahaan diperbarui.');
    }
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal mengubah akses perusahaan.');
    await fetchUsers({ silent: true });
  } finally {
    updatingCompanyUserId.value = null;
  }
};

const handleBulkCompany = async (companySlugs) => {
  if (!selectedIds.value.length || isBulkProcessing.value) return;
  isBulkProcessing.value = true;
  try {
    const res = await axios.post('/api/users/bulk-company', {
      ids: selectedIds.value,
      company_slugs: companySlugs,
    });
    notify.success(res.data?.message || 'Akses perusahaan pengguna diperbarui.');
    selectedIds.value = [];
    await fetchUsers({ silent: true });
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal memperbarui akses perusahaan.');
  } finally {
    isBulkProcessing.value = false;
  }
};

const handleBulkStatus = async (isActive) => {
  if (!selectedIds.value.length || isBulkProcessing.value) return;
  isBulkProcessing.value = true;
  try {
    const res = await axios.post('/api/users/bulk-status', {
      ids: selectedIds.value,
      is_active: isActive,
    });
    notify.success(res.data?.message || 'Status pengguna diperbarui.');
    selectedIds.value = [];
    await fetchUsers({ silent: true });
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal memperbarui status pengguna.');
  } finally {
    isBulkProcessing.value = false;
  }
};

const handleToggleStatus = async (user) => {
  if (!canEdit.value) return;
  try {
    const res = await axios.patch(`/api/users/${user.id}/toggle-status`);
    if (res.data?.success) {
      user.is_active = res.data.data.is_active;
    }
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal mengubah status pengguna.');
  }
};

const handleApproveUser = async (user) => {
  if (!canEdit.value) return;
  try {
    const res = await axios.patch(`/api/users/${user.id}/approve`);
    if (res.data?.success) {
      user.is_active = true;
      await fetchUsers();
    }
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal menyetujui akun pengguna.');
  }
};

const confirmDeleteUser = (user) => {
  if (!canDelete.value) return;
  userToDelete.value = user;
};

const executeDeleteUser = async () => {
  if (!canDelete.value || !userToDelete.value) return;
  isDeleting.value = true;
  try {
    await axios.delete(`/api/users/${userToDelete.value.id}`);
    userToDelete.value = null;
    await fetchUsers();
  } catch (err) {
    notify.error(err.response?.data?.message || 'Gagal menghapus pengguna.');
  } finally {
    isDeleting.value = false;
  }
};

const formatRole = (role) => {
  switch (role) {
    case 'admin':
      return 'Admin';
    case 'scm':
      return 'SCM';
    case 'ar':
      return 'AR';
    case 'telemarketing':
      return 'Telemarketing';
    case 'pajak':
      return 'Pajak';
    default:
      return role || '-';
  }
};

const getUserPermissions = (user) => {
  if (Array.isArray(user.effective_permissions)) return user.effective_permissions;
  if (Array.isArray(user.permissions)) {
    return user.permissions;
  }
  return roleDefaults.value[user.role] || [];
};

</script>
