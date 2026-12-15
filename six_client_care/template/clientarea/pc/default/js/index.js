(function(){
  'use strict';
  function api(method,path,data){const config={method,url:'/six_client_care/messages'+path};config[method==='get'?'params':'data']=data||{};return Axios(config).then(response=>{const r=response.data;if(!r||Number(r.status)!==200)throw new Error((r&&r.msg)||'请求未完成');return r.data;}).catch(error=>{if(error.code==='SIX_SESSION_CHANGED')throw error;const r=error.response?error.response.data:error.data;throw new Error((r&&r.msg)||error.message||'网络请求失败，请重试');});}
  let mounted=false;
  function mount(){
    const root=document.getElementById('six-care-inbox');if(mounted||!root)return;mounted=true;
    if(typeof Vue==='undefined'||typeof Axios==='undefined'){const root=document.getElementById('six-care-inbox');root.removeAttribute('v-cloak');root.textContent='消息页面加载失败，请刷新重试。';return;}
    Vue.prototype.lang=window.lang||{};
    const components={};
    if(typeof asideMenu!=='undefined')components.asideMenu=asideMenu;
    if(typeof topMenu!=='undefined')components.topMenu=topMenu;
    new Vue({el:'#six-care-inbox',components,mounted(){document.title='关怀消息';},data(){return {list:[],count:0,unread:0,page:1,onlyUnread:false,message:null,error:'',loading:false,busy:false,sequence:0,pendingRead:null};},created(){this.load();},methods:{
      showError(e){this.error=e.message;if(e.code==='SIX_SESSION_CHANGED'){this.sequence++;this.list=[];this.count=0;this.unread=0;this.message=null;this.loading=false;}},
      async load() {
        const seq = ++this.sequence;
        this.loading = true;
        this.error = '';
        try {
          if (this.pendingRead) {
            const saveError = await this.pendingRead;
            if (seq !== this.sequence) return;
            if (saveError) {
              this.showError(saveError);
              if (saveError.code === 'SIX_SESSION_CHANGED') return;
            }
          }
          const limit = 20;
          const result = await api('get', '', {page: this.page, limit, unread: this.onlyUnread ? 1 : 0});
          if (seq === this.sequence) {
            const lastPage = Math.max(1, Math.ceil(Number(result.count) / limit));
            if (this.page > lastPage) {
              this.page = lastPage;
              return this.load();
            }
            this.list = result.list;
            this.count = Number(result.count);
            this.unread = Number(result.unread);
          }
        } catch (error) {
          if (seq === this.sequence) {
            this.showError(error);
            this.list = [];
          }
        } finally {
          if (seq === this.sequence) this.loading = false;
        }
      },
      async open(m) {
        if (this.busy) return;
        const seq = this.sequence;
        this.busy = true;
        this.error = '';
        try {
          const message = await api('get', '/' + m.id);
          if (seq !== this.sequence) return;
          this.message = message;
          this.pendingRead = api('put', '/' + m.id).then(() => null, error => error);
          const saveError = await this.pendingRead;
          if (seq !== this.sequence) return;
          if (saveError) throw saveError;
          if (!Number(message.read_at)) {
            message.read_at = Math.floor(Date.now() / 1000);
            this.unread = Math.max(0, this.unread - 1);
          }
        } catch (error) {
          if (seq === this.sequence) this.showError(error);
        } finally {
          this.pendingRead = null;
          this.busy = false;
        }
      },
      async remove(m){if(this.busy||!confirm('删除这条关怀消息？'))return;const seq=this.sequence;this.busy=true;this.error='';try{await api('delete','/'+m.id);if(seq!==this.sequence)return;if(this.message&&this.message.id===m.id)this.message=null;if(this.list.length===1&&this.page>1)this.page--;await this.load();}catch(e){if(seq===this.sequence)this.showError(e);}finally{this.busy=false;}},
      formatTime(value){return new Intl.DateTimeFormat('zh-CN',{year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(new Date(Number(value)*1000));}
    }});
  }
  if(document.readyState==='complete')mount();else {const previousOnload=window.onload;window.onload=function(event){mount();if(typeof previousOnload==='function')previousOnload.call(window,event);};}
})();
