-- Run this once in the Supabase SQL Editor for the project used by Vercel.
-- This is separate from schema.sql, which is only for the local MySQL/XAMPP backend.

create table if not exists public.profiles (
  id uuid primary key references auth.users(id) on delete cascade,
  email text,
  role text not null default 'pending' check (role in ('pending', 'admin')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create unique index if not exists profiles_email_lower_unique
  on public.profiles (lower(email)) where email is not null;

create table if not exists public.clients (
  id uuid primary key default gen_random_uuid(),
  name text not null,
  company text,
  email text not null,
  email_normalized text generated always as (lower(email)) stored unique,
  phone text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.requests (
  id uuid primary key default gen_random_uuid(),
  reference text not null unique,
  submission_key uuid unique,
  client_id uuid not null references public.clients(id) on delete restrict,
  project_type text not null,
  desired_delay text,
  description text not null,
  language text not null default 'fr' check (language in ('fr', 'en', 'ar')),
  status text not null default 'new' check (status in (
    'new', 'analyzing', 'info_requested', 'studying', 'quote_sent',
    'awaiting_approval', 'accepted', 'in_progress', 'completed',
    'rejected', 'archived'
  )),
  verified_email text,
  verified_provider text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  archived_at timestamptz
);
create index if not exists requests_status_created_idx on public.requests(status, created_at desc);
create index if not exists requests_type_created_idx on public.requests(project_type, created_at desc);

create table if not exists public.request_files (
  id uuid primary key default gen_random_uuid(),
  request_id uuid not null references public.requests(id) on delete cascade,
  original_name text not null,
  storage_path text not null unique,
  content_type text not null,
  size_bytes integer not null check (size_bytes > 0),
  created_at timestamptz not null default now()
);
create index if not exists request_files_request_idx on public.request_files(request_id);

create table if not exists public.request_notes (
  id uuid primary key default gen_random_uuid(),
  request_id uuid not null references public.requests(id) on delete cascade,
  author_id uuid not null references public.profiles(id) on delete restrict,
  body text not null,
  created_at timestamptz not null default now()
);
create index if not exists request_notes_request_created_idx on public.request_notes(request_id, created_at desc);

create table if not exists public.request_history (
  id uuid primary key default gen_random_uuid(),
  request_id uuid not null references public.requests(id) on delete cascade,
  actor_id uuid references public.profiles(id) on delete set null,
  event_type text not null,
  old_status text,
  new_status text,
  details jsonb not null default '{}'::jsonb,
  created_at timestamptz not null default now()
);
create index if not exists request_history_request_created_idx on public.request_history(request_id, created_at desc);

create table if not exists public.notifications (
  id uuid primary key default gen_random_uuid(),
  request_id uuid references public.requests(id) on delete set null,
  channel text not null default 'email' check (channel = 'email'),
  recipient text not null,
  notification_type text not null,
  status text not null check (status in ('sent', 'failed', 'skipped')),
  provider_id text,
  error_message text,
  created_at timestamptz not null default now()
);

create table if not exists public.activity_logs (
  id uuid primary key default gen_random_uuid(),
  actor_id uuid references public.profiles(id) on delete set null,
  request_id uuid references public.requests(id) on delete set null,
  action text not null,
  details jsonb not null default '{}'::jsonb,
  created_at timestamptz not null default now()
);
create index if not exists activity_logs_created_idx on public.activity_logs(created_at desc);

create table if not exists public.submission_rate_limits (
  ip_hash text primary key,
  window_started_at timestamptz not null default now(),
  hits integer not null default 1 check (hits > 0)
);

create sequence if not exists public.request_reference_seq;

create or replace function public.sync_profile_from_auth_user()
returns trigger
language plpgsql
security definer
set search_path = public, pg_temp
as $$
begin
  insert into public.profiles (id, email)
  values (new.id, lower(new.email))
  on conflict (id) do update
    set email = excluded.email, updated_at = now();
  return new;
end;
$$;

drop trigger if exists abb_profile_after_auth_insert on auth.users;
create trigger abb_profile_after_auth_insert
  after insert on auth.users
  for each row execute function public.sync_profile_from_auth_user();

drop trigger if exists abb_profile_after_auth_email_update on auth.users;
create trigger abb_profile_after_auth_email_update
  after update of email on auth.users
  for each row execute function public.sync_profile_from_auth_user();

insert into public.profiles (id, email)
select id, lower(email) from auth.users
on conflict (id) do update
  set email = excluded.email, updated_at = now();

create or replace function public.consume_submission_limit(p_ip_hash text)
returns boolean
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_hits integer;
begin
  insert into public.submission_rate_limits (ip_hash, window_started_at, hits)
  values (p_ip_hash, now(), 1)
  on conflict (ip_hash) do update
    set hits = case
          when public.submission_rate_limits.window_started_at <= now() - interval '10 minutes' then 1
          else public.submission_rate_limits.hits + 1
        end,
        window_started_at = case
          when public.submission_rate_limits.window_started_at <= now() - interval '10 minutes' then now()
          else public.submission_rate_limits.window_started_at
        end
  returning hits into v_hits;

  return v_hits <= 5;
end;
$$;

create or replace function public.create_submission(
  p_request_id uuid,
  p_submission_key uuid,
  p_client jsonb,
  p_data jsonb,
  p_files jsonb
)
returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_client_id uuid;
  v_request_id uuid;
  v_reference text;
  v_existing record;
begin
  if p_submission_key is not null then
    select r.id, r.reference into v_existing
    from public.requests r
    join public.clients c on c.id = r.client_id
    where r.submission_key = p_submission_key
      and c.email_normalized = lower(p_client->>'email')
    limit 1;
    if found then
      return jsonb_build_object('id', v_existing.id, 'reference', v_existing.reference, 'duplicate', true);
    end if;
  end if;

  insert into public.clients (name, company, email, phone)
  values (
    p_client->>'name',
    nullif(p_client->>'company', ''),
    lower(p_client->>'email'),
    nullif(p_client->>'phone', '')
  )
  on conflict (email_normalized) do update
    set name = excluded.name,
        company = excluded.company,
        phone = excluded.phone,
        updated_at = now()
  returning id into v_client_id;

  v_reference := 'ABB-' || to_char(now() at time zone 'UTC', 'YYYY') || '-' ||
    lpad(nextval('public.request_reference_seq')::text, 5, '0');

  insert into public.requests (
    id, reference, submission_key, client_id, project_type, desired_delay,
    description, language, verified_email, verified_provider
  )
  values (
    p_request_id, v_reference, p_submission_key, v_client_id,
    p_data->>'project_type', nullif(p_data->>'desired_delay', ''),
    p_data->>'description', coalesce(nullif(p_data->>'language', ''), 'fr'),
    p_data->>'verified_email', p_data->>'verified_provider'
  )
  on conflict (submission_key) do nothing
  returning id, reference into v_request_id, v_reference;

  if not found then
    select r.id, r.reference into v_existing
    from public.requests r
    join public.clients c on c.id = r.client_id
    where r.submission_key = p_submission_key
      and c.email_normalized = lower(p_client->>'email')
    limit 1;
    if found then
      return jsonb_build_object('id', v_existing.id, 'reference', v_existing.reference, 'duplicate', true);
    end if;
    raise exception 'Submission key is already associated with another request';
  end if;

  insert into public.request_files (request_id, original_name, storage_path, content_type, size_bytes)
  select v_request_id, f.original_name, f.storage_path, f.content_type, f.size_bytes
  from jsonb_to_recordset(coalesce(p_files, '[]'::jsonb)) as f(
    original_name text, storage_path text, content_type text, size_bytes integer
  );

  insert into public.request_history (request_id, event_type, new_status, details)
  values (v_request_id, 'request_received', 'new', jsonb_build_object('reference', v_reference));
  insert into public.activity_logs (request_id, action, details)
  values (v_request_id, 'request_received', jsonb_build_object('reference', v_reference));

  return jsonb_build_object('id', v_request_id, 'reference', v_reference, 'duplicate', false);
end;
$$;

create or replace function public.log_notification(
  p_request_id uuid,
  p_recipient text,
  p_type text,
  p_status text,
  p_provider_id text,
  p_error text
)
returns void
language sql
security definer
set search_path = public, pg_temp
as $$
  insert into public.notifications (
    request_id, recipient, notification_type, status, provider_id, error_message
  ) values (p_request_id, p_recipient, p_type, p_status, p_provider_id, p_error);
$$;

create or replace function public.admin_change_request_status(
  p_request_id uuid,
  p_actor_id uuid,
  p_status text
)
returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_request public.requests%rowtype;
begin
  select * into v_request
  from public.requests
  where id = p_request_id
  for update;
  if not found then
    return null;
  end if;

  if v_request.status = p_status then
    return jsonb_build_object(
      'id', v_request.id, 'reference', v_request.reference,
      'status', v_request.status, 'changed', false
    );
  end if;

  update public.requests
  set status = p_status,
      archived_at = case when p_status = 'archived' then coalesce(archived_at, now()) else null end,
      updated_at = now()
  where id = p_request_id;

  insert into public.request_history (
    request_id, actor_id, event_type, old_status, new_status, details
  ) values (
    p_request_id, p_actor_id, 'status_changed', v_request.status, p_status,
    jsonb_build_object('from', v_request.status, 'to', p_status)
  );
  insert into public.activity_logs (actor_id, request_id, action, details)
  values (
    p_actor_id, p_request_id, 'status_changed',
    jsonb_build_object('from', v_request.status, 'to', p_status)
  );

  return jsonb_build_object(
    'id', v_request.id, 'reference', v_request.reference,
    'status', p_status, 'changed', true
  );
end;
$$;

create or replace function public.admin_add_request_note(
  p_request_id uuid,
  p_actor_id uuid,
  p_body text
)
returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_note public.request_notes%rowtype;
begin
  if not exists (select 1 from public.requests where id = p_request_id) then
    return null;
  end if;

  insert into public.request_notes (request_id, author_id, body)
  values (p_request_id, p_actor_id, p_body)
  returning * into v_note;
  insert into public.request_history (request_id, actor_id, event_type, details)
  values (p_request_id, p_actor_id, 'note_added', jsonb_build_object('note_id', v_note.id));
  insert into public.activity_logs (actor_id, request_id, action, details)
  values (p_actor_id, p_request_id, 'note_added', jsonb_build_object('note_id', v_note.id));

  return to_jsonb(v_note);
end;
$$;

create or replace function public.admin_dashboard_stats()
returns jsonb
language sql
security definer
set search_path = public, pg_temp
as $$
  select jsonb_build_object(
    'total', (select count(*) from public.requests),
    'statuses', (
      select jsonb_object_agg(s.status, coalesce(c.total, 0))
      from unnest(array[
        'new', 'analyzing', 'info_requested', 'studying', 'quote_sent',
        'awaiting_approval', 'accepted', 'in_progress', 'completed', 'rejected', 'archived'
      ]) as s(status)
      left join (
        select status, count(*) as total from public.requests group by status
      ) c using (status)
    ),
    'monthly', (
      select coalesce(jsonb_agg(jsonb_build_object(
        'month', m.month::date, 'count', coalesce(c.total, 0)
      ) order by m.month), '[]'::jsonb)
      from generate_series(
        date_trunc('month', now()) - interval '11 months',
        date_trunc('month', now()),
        interval '1 month'
      ) as m(month)
      left join (
        select date_trunc('month', created_at) as month, count(*) as total
        from public.requests group by 1
      ) c using (month)
    ),
    'byType', (
      select coalesce(jsonb_agg(jsonb_build_object('type', project_type, 'count', total) order by total desc), '[]'::jsonb)
      from (
        select project_type, count(*) as total
        from public.requests group by project_type
      ) types
    ),
    'accepted', (
      select count(*) from public.requests
      where status in ('accepted', 'in_progress', 'completed')
    ),
    'conversionRate', coalesce((
      select round(
        count(*) filter (where status in ('accepted', 'in_progress', 'completed')) * 100.0 /
        nullif(count(*), 0), 1
      )
      from public.requests
    ), 0),
    'activity', (
      select coalesce(jsonb_agg(to_jsonb(recent)), '[]'::jsonb)
      from (
        select a.action, a.details, a.created_at, r.reference,
          coalesce(p.email, 'Système') as actor
        from public.activity_logs a
        left join public.requests r on r.id = a.request_id
        left join public.profiles p on p.id = a.actor_id
        order by a.created_at desc
        limit 12
      ) recent
    )
  );
$$;

insert into storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
values (
  'request-files', 'request-files', false, 4400000,
  array[
    'application/pdf', 'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'image/jpeg', 'image/png', 'application/acad', 'image/vnd.dxf',
    'application/zip', 'application/octet-stream'
  ]
)
on conflict (id) do update
  set public = false,
      file_size_limit = excluded.file_size_limit,
      allowed_mime_types = excluded.allowed_mime_types;

do $$
declare
  v_table text;
begin
  foreach v_table in array array[
    'profiles', 'clients', 'requests', 'request_files', 'request_notes',
    'request_history', 'notifications', 'activity_logs', 'submission_rate_limits'
  ] loop
    execute format('alter table public.%I enable row level security', v_table);
    execute format('revoke all on table public.%I from public, anon, authenticated', v_table);
    execute format('grant all on table public.%I to service_role', v_table);
  end loop;
end;
$$;

grant usage, select on all sequences in schema public to service_role;

revoke all on function public.sync_profile_from_auth_user() from public, anon, authenticated;
revoke all on function public.consume_submission_limit(text) from public, anon, authenticated;
revoke all on function public.create_submission(uuid, uuid, jsonb, jsonb, jsonb) from public, anon, authenticated;
revoke all on function public.log_notification(uuid, text, text, text, text, text) from public, anon, authenticated;
revoke all on function public.admin_change_request_status(uuid, uuid, text) from public, anon, authenticated;
revoke all on function public.admin_add_request_note(uuid, uuid, text) from public, anon, authenticated;
revoke all on function public.admin_dashboard_stats() from public, anon, authenticated;

grant execute on function public.consume_submission_limit(text) to service_role;
grant execute on function public.create_submission(uuid, uuid, jsonb, jsonb, jsonb) to service_role;
grant execute on function public.log_notification(uuid, text, text, text, text, text) to service_role;
grant execute on function public.admin_change_request_status(uuid, uuid, text) to service_role;
grant execute on function public.admin_add_request_note(uuid, uuid, text) to service_role;
grant execute on function public.admin_dashboard_stats() to service_role;
