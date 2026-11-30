-- ============================================================================
-- Kivern & Kundai Funeral Services — Supabase (PostgreSQL) Schema
-- Step 1: Tables, Constraints, Indexes, and Row Level Security (RLS)
-- ============================================================================

-- Enable UUID generation if not already active in Supabase
create extension if not exists "pgcrypto";

-- ----------------------------------------------------------------------------
-- 1. Primary Policy Applications Table
-- ----------------------------------------------------------------------------
create table if not exists public.policy_applications (
    id uuid primary key default gen_random_uuid(),
    reference_code text not null unique
        check (char_length(reference_code) between 6 and 32),

    -- Selected plan & server-verified pricing
    plan_code text not null
        check (plan_code in ('diamond', 'family', 'emerald')),
    plan_name text not null
        check (char_length(btrim(plan_name)) between 3 and 80),
    payment_mode text not null
        check (payment_mode in (
            'Monthly Cash at Office',
            'EcoCash / Mobile Money',
            'Bank Debit Order / Transfer'
        )),
    family_units integer not null default 1
        check (family_units between 1 and 10),
    covered_members_count integer not null
        check (covered_members_count between 5 and 50),
    monthly_total_usd numeric(8, 2) not null
        check (monthly_total_usd >= 5.00 and monthly_total_usd <= 90.00),
    food_allowance_usd numeric(8, 2) not null default 0.00
        check (food_allowance_usd >= 0.00 and food_allowance_usd <= 1000.00),

    -- Principal member (proposer) details
    proposer_surname text not null
        check (char_length(btrim(proposer_surname)) between 1 and 80),
    proposer_firstname text not null
        check (char_length(btrim(proposer_firstname)) between 1 and 80),
    proposer_national_id text not null
        check (char_length(btrim(proposer_national_id)) between 5 and 30),
    proposer_dob date not null
        check (proposer_dob >= date '1900-01-01' and proposer_dob <= current_date),
    proposer_phone text not null
        check (char_length(btrim(proposer_phone)) between 7 and 25),
    proposer_address text not null
        check (char_length(btrim(proposer_address)) between 5 and 250),

    -- Operational tracking
    status text not null default 'pending'
        check (status in ('pending', 'verified', 'active', 'rejected')),
    sheets_synced boolean not null default false,
    email_notified boolean not null default false,
    client_ip_hash text
        check (client_ip_hash is null or char_length(client_ip_hash) = 64),
    created_at timestamptz not null default now()
);

create index if not exists idx_policy_applications_created_at
    on public.policy_applications (created_at desc);

create index if not exists idx_policy_applications_national_id
    on public.policy_applications (proposer_national_id);

-- ----------------------------------------------------------------------------
-- 2. Covered Family Dependents Table (Up to 5 per application)
-- ----------------------------------------------------------------------------
create table if not exists public.policy_dependents (
    id uuid primary key default gen_random_uuid(),
    application_id uuid not null
        references public.policy_applications(id) on delete cascade,
    dependent_order smallint not null
        check (dependent_order between 1 and 5),
    full_name text not null
        check (char_length(btrim(full_name)) between 1 and 120),
    relationship text not null
        check (relationship in ('Spouse', 'Child', 'Parent', 'Extended Family')),
    date_of_birth date not null
        check (date_of_birth >= date '1900-01-01' and date_of_birth <= current_date),
    national_id text
        check (national_id is null or char_length(btrim(national_id)) <= 30),
    created_at timestamptz not null default now(),

    unique (application_id, dependent_order)
);

create index if not exists idx_policy_dependents_application_id
    on public.policy_dependents (application_id);

-- ----------------------------------------------------------------------------
-- 3. Row Level Security (RLS) — Deny all public/anon access by default
-- ----------------------------------------------------------------------------
alter table public.policy_applications enable row level security;
alter table public.policy_dependents enable row level security;

-- Revoke direct table privileges from anon and authenticated roles;
-- only the server-side PHP service_role key (which bypasses RLS) can access.
revoke all on table public.policy_applications from anon, authenticated;
revoke all on table public.policy_dependents from anon, authenticated;
