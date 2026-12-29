#!/usr/bin/env python3
"""Frontend file scope only. Never connects to a database or changes service configuration."""
import hashlib,json,os,pathlib,shutil,stat,subprocess,sys

def digest(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()
def files(root,skip=()):
    out={}
    for base,dirs,names in os.walk(root,followlinks=False):
        rel=pathlib.Path(base).relative_to(root).as_posix()
        dirs[:]=[d for d in dirs if (d if rel=='.' else rel+'/'+d) not in skip]
        for name in dirs+names:
            p=pathlib.Path(base)/name
            if p.is_symlink():raise RuntimeError('UI_SOURCE_SYMLINK_REVIEW_REQUIRED:'+str(p.relative_to(root)))
        for name in names:
            p=pathlib.Path(base)/name
            if not p.is_file() or p.stat().st_nlink!=1:raise RuntimeError('UI_REGULAR_SINGLE_LINK_FILE_REQUIRED')
            out[p.relative_to(root).as_posix()]=digest(p)
    return out

def private_env_stat(s,uid,gid):
    # Existing CloudPanel env files may be 0644. Reading them as root is not
    # publication: copy exact bytes into the private candidate and seal to 0640.
    # Never modify the original. Reject foreign owners and non-owner writers.
    return s.st_uid in (0,uid) and not s.st_mode&0o022

def repair_env_source(p,uid,gid,expected):
    # Only the reported 0664 case, in this canonical domain root. Never follow
    # links, change owner/content, or accept a foreign owner/group.
    if p.parent.resolve()!=p.parent or p.resolve()!=p:
        raise RuntimeError('UI_ENV_CANONICAL_PATH_REQUIRED:'+p.name)
    fd=os.open(p,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK)
    try:
        before=os.fstat(fd)
        if (not stat.S_ISREG(before.st_mode) or before.st_nlink!=1 or
            before.st_uid not in (0,uid) or before.st_gid not in (0,gid) or
            stat.S_IMODE(before.st_mode)!=0o664):
            raise RuntimeError('UI_ENV_REPAIR_SCOPE_REQUIRED:'+p.name)
        with os.fdopen(os.dup(fd),'rb') as stream:
            if hashlib.sha256(stream.read()).hexdigest()!=expected:
                raise RuntimeError('UI_ENV_CONTENT_CHANGED:'+p.name)
        os.fchmod(fd,0o644)  # Remove group write only; retain old runtime readability.
        after=os.fstat(fd);current=p.lstat()
        if ((after.st_dev,after.st_ino)!=(current.st_dev,current.st_ino) or
            after.st_uid!=before.st_uid or after.st_gid!=before.st_gid or
            after.st_nlink!=1 or stat.S_IMODE(after.st_mode)!=0o644 or digest(p)!=expected):
            raise RuntimeError('UI_ENV_REPAIR_VERIFY_FAILED:'+p.name)
    finally:os.close(fd)
    return {'file':p.name,'before_mode':'0664','after_mode':'0644','content_unchanged':True}

def require_env_source(p,uid,gid,expected):
    s=p.lstat()
    if not private_env_stat(s,uid,gid):
        if stat.S_IMODE(s.st_mode)==0o664:
            return repair_env_source(p,uid,gid,expected)
        raise RuntimeError('UI_ENV_SOURCE_UNTRUSTED:'+p.name+':mode='+oct(stat.S_IMODE(s.st_mode)))
    return None

def stage(repo,commit,live,work,uid,gid):
    candidate=work/'candidate'
    expected=files(candidate)
    original=files(live,('node_modules','.next','.git'))
    persistent={};env_repairs=[]
    for rel,sha in original.items():
        if rel in expected:
            # App source changes are expected; public assets are unchanged by this patch.
            if rel.startswith('public/') and expected[rel]!=sha:raise RuntimeError('UI_MODIFIED_PUBLIC_ASSET_REVIEW_REQUIRED:'+rel)
            continue
        if rel in ('next-env.d.ts','tsconfig.tsbuildinfo','AGENTS.md') or rel.startswith(('tests/','docs/')):continue
        if rel.startswith('.env') and '/' not in rel:
            p=live/rel
            repair=require_env_source(p,uid,gid,sha)
            if repair:env_repairs.append(repair)
        elif not rel.startswith(('public/','.well-known/')):raise RuntimeError('UI_UNMANAGED_PATH_REVIEW_REQUIRED:'+rel)
        p=candidate/rel;p.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(live/rel,p);os.chown(p,uid,gid)
        if rel.startswith('.env'):p.chmod(0o600)
        persistent[rel]=sha
    envs=[r for r in persistent if r.startswith('.env')]
    if not envs:raise RuntimeError('UI_EXISTING_PRODUCTION_ENV_REQUIRED')
    # Never print private environment contents; Next uses the preserved files.
    data={'env_permission_repairs':env_repairs,'commit':commit,'source':expected,'original_source':original,'persistent':persistent,'old_build_id':(live/'.next/BUILD_ID').read_text().strip()}
    (work/'files-private.json').write_text(json.dumps(data));(work/'files-private.json').chmod(0o600)
    for p in [candidate,*candidate.rglob('*')]:
        if p.is_symlink():raise RuntimeError('UI_CANDIDATE_LINK_FORBIDDEN')
        os.chown(p,uid,gid)

def check(work,root,persistent_only=False):
    data=json.loads((work/'files-private.json').read_text())
    expected_public={r.removeprefix('public/') for r in data['source']|data['persistent'] if r.startswith('public/')}
    if set(files(root/'public'))!=expected_public:raise RuntimeError('UI_NEW_PUBLIC_FILES_REQUIRE_REVIEW')
    for rel,sha in data['persistent'].items():
        p=root/rel
        if p.is_symlink() or not p.is_file() or digest(p)!=sha:raise RuntimeError('UI_PRODUCTION_CONFIGURATION_OR_FILES_DRIFT')
    if not persistent_only:
        for rel,sha in data['source'].items():
            p=root/rel
            if p.is_symlink() or not p.is_file() or digest(p)!=sha:raise RuntimeError('UI_APPROVED_SOURCE_DRIFT:'+rel)

def seal(root,uid,gid):
    for base,dirs,names in os.walk(root,followlinks=False):
        for name in dirs+names:
            p=pathlib.Path(base)/name
            if p.is_symlink():
                if os.path.isabs(os.readlink(p)) or not p.resolve().is_relative_to(root.resolve()):raise RuntimeError('UI_EXTERNAL_BUILD_LINK_FORBIDDEN')
                continue
            s=p.stat()
            if p.is_file() and s.st_nlink!=1:raise RuntimeError('UI_BUILD_HARDLINK_FORBIDDEN')
            os.chown(p,0,gid if name.startswith('.env') else 0)
            p.chmod(0o755 if p.is_dir() or s.st_mode&0o111 else 0o640 if name.startswith('.env') else 0o644)
    os.chown(root,0,0);root.chmod(0o755)
    cache=root/'.next/cache';cache.mkdir(exist_ok=True)
    for p in [cache,*cache.rglob('*')]:
        if p.is_symlink():raise RuntimeError('UI_CACHE_LINK_FORBIDDEN')
        os.chown(p,uid,gid);p.chmod(0o750 if p.is_dir() else 0o640)

def assets(root,html,url):
    import re,urllib.parse,urllib.request
    urls=set(re.findall(r'(?:src|href)="(/_next/static/[^"<>?]+)(?:\?[^"<>]*)?"',pathlib.Path(html).read_text(encoding='utf-8')))
    if not urls:raise RuntimeError('UI_RENDERED_ASSETS_REQUIRED')
    for rel in urls:
        part=urllib.parse.unquote(rel.removeprefix('/_next/'))
        if '..' in pathlib.PurePosixPath(part).parts:raise RuntimeError('UI_ASSET_SCOPE_REQUIRED')
        p=root/'.next'/part
        if not p.is_file():raise RuntimeError('UI_ASSET_NOT_IN_APPROVED_BUILD')
        with urllib.request.urlopen(url+rel,timeout=15) as r:
            if r.status!=200 or hashlib.sha256(r.read()).hexdigest()!=digest(p):raise RuntimeError('UI_SERVED_ASSET_MISMATCH')
    text=''.join(p.read_text(encoding='utf-8',errors='replace') for p in (root/'.next/static').rglob('*.js'))
    for label in ('+ إضافة سيارة','+ إضافة سائق'):
        if label not in text and json.dumps(label,ensure_ascii=True)[1:-1] not in text:raise RuntimeError('UI_QUICK_ADD_NOT_IN_BUILD')

if __name__=='__main__':
    try:
        mode=sys.argv[1];args=sys.argv[2:]
        if mode=='stage':stage(args[0],args[1],pathlib.Path(args[2]),pathlib.Path(args[3]),int(args[4]),int(args[5]))
        elif mode=='old-check':
            work=pathlib.Path(args[0]);root=pathlib.Path(args[1]);data=json.loads((work/'files-private.json').read_text());
            if files(root,('node_modules','.next','.git'))!=data['original_source']:raise RuntimeError('UI_LIVE_SOURCE_CHANGED_DURING_BUILD')
        elif mode=='check':check(pathlib.Path(args[0]),pathlib.Path(args[1]),len(args)>2)
        elif mode=='seal':seal(pathlib.Path(args[0]),int(args[1]),int(args[2]))
        elif mode=='assets':assets(pathlib.Path(args[0]),args[1],args[2])
        else:raise RuntimeError('UI_FILE_MODE_REQUIRED')
    except Exception as e:
        print(str(e) if isinstance(e,RuntimeError) else 'UI_PRIVATE_FILE_CHECK_FAILED',file=sys.stderr);sys.exit(78)
