
import time,resource,statistics as st,sys
from fastembed import TextEmbedding
from fastembed.rerank.cross_encoder import TextCrossEncoder
C=sys.argv[1]
para=("Orders within the country arrive in two to four working days. We ship to every EU member state using a tracked courier, and delivery normally takes three to five working days once the parcel leaves our warehouse. If your parcel is late, contact support with your order number and we will open a trace with the courier. ")
docs=[(f"Shipping and delivery section {i}. "+para*5)[:1600] for i in range(30)]
q="How long does delivery to Germany take and can I track it?"
def med(f,n=4):
    f();t=[]
    for _ in range(n):
        s=time.perf_counter();f();t.append(time.perf_counter()-s)
    return round(st.median(t),3)
rss=lambda:round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss/1e6,2)
kind,name=sys.argv[2],sys.argv[3]
if kind=='E':
    m=TextEmbedding(name,threads=4,cache_dir=C)
    print('E',name,'dim',len(list(m.embed([q]))[0]),'query_s',med(lambda:list(m.query_embed([q]))),'8chunks_s',med(lambda:list(m.embed(docs[:8],batch_size=4)),2),'peakGB',rss(),flush=True)
else:
    m=TextCrossEncoder(name,threads=4,cache_dir=C)
    print('R',name,{n:med(lambda:list(m.rerank(q,docs[:n],batch_size=8)),2) for n in (8,12,20,30)},'short',{n:med(lambda:list(m.rerank(q,[d[:700] for d in docs[:n]],batch_size=8)),2) for n in (12,20,30)},'peakGB',rss(),flush=True)
